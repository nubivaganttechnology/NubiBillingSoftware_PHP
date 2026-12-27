<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Responses\ApiResponse;
use App\Mail\ComplaintTicketRaisedMail;
use App\Models\User;
use App\Services\Email\EmailManagerService;
use App\Services\SuperUserAlertService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class ComplaintController extends Controller
{
    /**
     * Determine whether the authenticated user may view a complaint and its attachment.
     */
    private function canAccessComplaint(User $user, object $complaint): bool
    {
        if ($user->isAdmin()) {
            return true;
        }

        if ((string) ($complaint->user_id ?? '') === (string) $user->id) {
            return true;
        }

        // Business owners may view complaints filed for businesses they own/control;
        // regular staff members may only view complaints they created themselves.
        $isStaff = strtoupper((string) $user->role) === 'STAFF';
        $businessId = (string) ($complaint->business_id ?? '');

        return ! $isStaff && $businessId !== '' && $user->canAccessBusiness($businessId);
    }

    /**
     * Sanitize an attachment filename to prevent path traversal and header injection.
     */
    private function sanitizeFilename(?string $name, string $fallback): string
    {
        $base = basename(str_replace('\\', '/', trim((string) $name)));
        $clean = preg_replace('/[^A-Za-z0-9._-]/', '_', $base) ?: '';
        $clean = ltrim($clean, '.');

        return $clean !== '' ? Str::limit($clean, 120, '') : $fallback;
    }

    /**
     * Strip internal storage path metadata before returning complaint JSON.
     */
    private function formatComplaint(object $complaint): object
    {
        $complaint->timeline = $complaint->timeline ? json_decode($complaint->timeline, true) : [];
        $systemLogs = $complaint->system_logs ? json_decode($complaint->system_logs, true) : null;
        if (is_array($systemLogs)) {
            unset($systemLogs['_attachment_storage_path'], $systemLogs['_attachment_disk']);
        }
        $complaint->system_logs = $systemLogs;

        return $complaint;
    }

    /**
     * Validate and detect raster image MIME type from raw bytes.
     *
     * @return array{mime: string, ext: string}|null
     */
    private function detectAllowedImage(string $rawBytes): ?array
    {
        if ($rawBytes === '' || strlen($rawBytes) > 10 * 1024 * 1024) {
            return null;
        }

        $info = @getimagesizefromstring($rawBytes);
        if ($info === false || empty($info['mime'])) {
            return null;
        }

        return match (strtolower((string) $info['mime'])) {
            'image/jpeg', 'image/jpg' => ['mime' => 'image/jpeg', 'ext' => 'jpg'],
            'image/png' => ['mime' => 'image/png', 'ext' => 'png'],
            'image/webp' => ['mime' => 'image/webp', 'ext' => 'webp'],
            default => null,
        };
    }

    /**
     * List complaints scoped strictly to the authenticated user / authorized business.
     */
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! $user) {
            return ApiResponse::error('Unauthenticated.', 401);
        }

        $requestedBusinessId = trim((string) ($request->query('business_id') ?? ''));
        $query = DB::table('user_complaints');

        if ($user->isAdmin()) {
            $requestedEmail = trim((string) ($request->query('user_email') ?? ''));
            if ($requestedBusinessId !== '') {
                $query->where('business_id', $requestedBusinessId);
            } elseif ($requestedEmail !== '') {
                $query->where('user_email', $requestedEmail);
            }
        } else {
            if ($requestedBusinessId !== '') {
                if (! $user->canAccessBusiness($requestedBusinessId)) {
                    return ApiResponse::error('Unauthorized access to this business.', 403, null, 'FORBIDDEN');
                }
                $query->where('business_id', $requestedBusinessId);
                if (strtoupper((string) $user->role) === 'STAFF') {
                    $query->where('user_id', (string) $user->id);
                }
            } else {
                $isStaff = strtoupper((string) $user->role) === 'STAFF';
                $accessibleIds = $isStaff ? [] : $user->accessibleBusinessIds();
                $userId = (string) $user->id;
                $query->where(function ($sub) use ($userId, $accessibleIds): void {
                    $sub->where('user_id', $userId);
                    if (! empty($accessibleIds)) {
                        $sub->orWhereIn('business_id', $accessibleIds);
                    }
                });
            }
        }

        $complaints = $query->orderBy('created_at', 'desc')->limit(100)->get();
        $formatted = $complaints->map(fn ($c) => $this->formatComplaint($c));

        return ApiResponse::success($formatted, 'Complaints retrieved.');
    }

    /**
     * Submit a new complaint for the authenticated user.
     */
    public function store(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! $user) {
            return ApiResponse::error('Unauthenticated.', 401);
        }

        $validated = $request->validate([
            'subject' => 'required|string|max:255',
            'description' => 'required|string',
            'category' => 'nullable|string|max:100',
            'priority' => 'nullable|string|max:50',
            'business_id' => 'nullable|string|max:255',
            'business_name' => 'nullable|string|max:255',
            'outlet_id' => 'nullable|string|max:255',
            'outlet_name' => 'nullable|string|max:255',
            'user_phone' => 'nullable|string|max:50',
            'page_name' => 'nullable|string|max:255',
            'device_platform' => 'nullable|string|max:100',
            'app_version' => 'nullable|string|max:100',
            'error_summary' => 'nullable|string',
            'error_details' => 'nullable|string',
            'system_logs' => 'nullable|array',
            'attachment_name' => 'nullable|string|max:255',
            'attachment_base64' => 'nullable|string',
            'attachment' => 'nullable|file|mimes:jpg,jpeg,png,webp|max:10240',
        ]);

        $businessId = trim((string) ($validated['business_id'] ?? ''));
        if ($businessId !== '') {
            if (! $user->canAccessBusiness($businessId)) {
                return ApiResponse::error('Unauthorized access to this business.', 403, null, 'FORBIDDEN');
            }
        } else {
            $businessId = $user->defaultBusinessId();
        }

        $outletId = trim((string) ($validated['outlet_id'] ?? ''));
        if ($outletId !== '') {
            $outletRow = DB::table('outlets')
                ->where('id', $outletId)
                ->where('is_deleted', 0)
                ->first();
            if (! $outletRow || ($businessId && (string) $outletRow->business_id !== (string) $businessId)) {
                return ApiResponse::error('Outlet does not belong to the authorized business.', 403, null, 'OUTLET_FORBIDDEN');
            }
        } else {
            $outletId = $user->outlet_id ?? null;
        }

        $id = (string) Str::uuid();
        $now = Carbon::now();

        // Generate human-friendly complaint code: CMP-10001, etc.
        $count = DB::table('user_complaints')->count();
        $code = 'CMP-'.str_pad((string) ($count + 1001), 5, '0', STR_PAD_LEFT);

        $initialTimeline = [
            [
                'stage' => 'SUBMITTED',
                'title' => 'Complaint Raised',
                'description' => 'Your complaint has been submitted and registered with ticket '.$code,
                'timestamp' => $now->toIso8601String(),
                'is_completed' => true,
            ],
            [
                'stage' => 'UNDER_REVIEW',
                'title' => 'Under Review',
                'description' => 'Technical support is evaluating the details',
                'timestamp' => null,
                'is_completed' => false,
            ],
            [
                'stage' => 'IN_PROGRESS',
                'title' => 'In Progress',
                'description' => 'Engineering team is working on the resolution',
                'timestamp' => null,
                'is_completed' => false,
            ],
            [
                'stage' => 'RESOLVED',
                'title' => 'Resolved',
                'description' => 'Issue resolved and verified',
                'timestamp' => null,
                'is_completed' => false,
            ],
        ];

        $attachmentUrl = null;
        $attachmentName = isset($validated['attachment_name'])
            ? $this->sanitizeFilename($validated['attachment_name'], 'screenshot.jpg')
            : null;
        $attachmentData = null;
        $storedPath = null;

        $rawBytes = null;
        if ($request->hasFile('attachment')) {
            $file = $request->file('attachment');
            $attachmentName = $this->sanitizeFilename($file->getClientOriginalName(), 'screenshot.jpg');
            $rawBytes = file_get_contents($file->getRealPath()) ?: null;
        } elseif ($request->filled('attachment_base64')) {
            $base64 = (string) $request->input('attachment_base64');
            $cleanBase64 = str_contains($base64, ',') ? substr($base64, strpos($base64, ',') + 1) : $base64;
            $decoded = base64_decode($cleanBase64, true);
            if ($decoded === false || $decoded === '') {
                return ApiResponse::error('Invalid attachment payload.', 422);
            }
            $rawBytes = $decoded;
        }

        if ($rawBytes !== null) {
            $imageMeta = $this->detectAllowedImage($rawBytes);
            if ($imageMeta === null) {
                return ApiResponse::error('Attachment must be a valid PNG, JPG, JPEG, or WEBP image (max 10 MB).', 422);
            }
            $storedPath = 'complaints/cmp_'.Str::uuid().'.'.$imageMeta['ext'];
            Storage::disk('private')->put($storedPath, $rawBytes);
            $attachmentUrl = route('api.v1.complaints.attachment', ['id' => $id], false);
            $attachmentName = $attachmentName ?? ('screenshot.'.$imageMeta['ext']);
            $attachmentData = 'data:'.$imageMeta['mime'].';base64,'.base64_encode($rawBytes);
        }

        $systemLogs = is_array($validated['system_logs'] ?? null) ? $validated['system_logs'] : [];
        if ($storedPath !== null) {
            $systemLogs['_attachment_storage_path'] = $storedPath;
            $systemLogs['_attachment_disk'] = 'private';
        }

        $data = [
            'id' => $id,
            'complaint_code' => $code,
            'business_id' => $businessId,
            'business_name' => $validated['business_name'] ?? null,
            'outlet_id' => $outletId,
            'outlet_name' => $validated['outlet_name'] ?? null,
            'user_id' => (string) $user->id,
            'user_name' => $user->name,
            'user_email' => $user->email,
            'user_phone' => $validated['user_phone'] ?? $user->phone,
            'subject' => $validated['subject'],
            'category' => $validated['category'] ?? 'GENERAL',
            'priority' => $validated['priority'] ?? 'MEDIUM',
            'description' => $validated['description'],
            'page_name' => $validated['page_name'] ?? null,
            'device_platform' => $validated['device_platform'] ?? null,
            'app_version' => $validated['app_version'] ?? null,
            'error_summary' => $validated['error_summary'] ?? null,
            'error_details' => $validated['error_details'] ?? null,
            'system_logs' => ! empty($systemLogs) ? json_encode($systemLogs) : null,
            'attachment_url' => $attachmentUrl,
            'attachment_name' => $attachmentName,
            'attachment_data' => $attachmentData,
            'status' => 'SUBMITTED',
            'admin_notes' => null,
            'resolution_summary' => null,
            'timeline' => json_encode($initialTimeline),
            'resolved_at' => null,
            'created_at' => $now,
            'updated_at' => $now,
        ];

        DB::table('user_complaints')->insert($data);

        app(SuperUserAlertService::class)->sendNewComplaintAlert($data, $user);

        if (! empty($user->email) && filter_var((string) $user->email, FILTER_VALIDATE_EMAIL)) {
            try {
                app(EmailManagerService::class)->send(
                    'support',
                    (string) $user->email,
                    new ComplaintTicketRaisedMail(
                        complaintCode: $code,
                        subjectLine: (string) $data['subject'],
                        category: strtoupper((string) $data['category']),
                        priority: strtoupper((string) $data['priority']),
                        reporterName: (string) ($user->name ?: 'Customer'),
                        statusLabel: (string) $data['status'],
                        businessName: ! empty($data['business_name']) ? (string) $data['business_name'] : null,
                        outletName: ! empty($data['outlet_name']) ? (string) $data['outlet_name'] : null,
                        submittedAtFormatted: $now->copy()->setTimezone('Asia/Kolkata')->format('d M Y, h:i A').' IST',
                    ),
                    [
                        'category' => 'COMPLAINT_ACK',
                        'business_id' => $businessId ?: null,
                        'user_id' => (string) $user->id,
                        'related_type' => 'user_complaint',
                        'related_id' => $id,
                        'throw_on_failure' => true,
                    ]
                );
            } catch (\Throwable $e) {
                Log::warning("SMTP delivery failure for support ticket confirmation [{$code}] to [{$user->email}]: ".$e->getMessage());
            }
        }

        $data['timeline'] = $initialTimeline;
        unset($systemLogs['_attachment_storage_path'], $systemLogs['_attachment_disk']);
        $data['system_logs'] = ! empty($systemLogs) ? $systemLogs : null;

        return ApiResponse::success($data, 'Complaint registered successfully.');
    }

    /**
     * Show complaint by ID or complaint code (authorized owner/staff/admin only).
     */
    public function show(Request $request, string $id): JsonResponse
    {
        $user = $request->user();
        if (! $user) {
            return ApiResponse::error('Unauthenticated.', 401);
        }

        $complaint = DB::table('user_complaints')
            ->where(function ($q) use ($id): void {
                $q->where('id', $id)->orWhere('complaint_code', $id);
            })
            ->first();

        if (! $complaint) {
            return ApiResponse::error('Complaint not found.', 404);
        }

        if (! $this->canAccessComplaint($user, $complaint)) {
            return ApiResponse::error('Unauthorized access to this complaint.', 403, null, 'FORBIDDEN');
        }

        return ApiResponse::success($this->formatComplaint($complaint), 'Complaint details retrieved.');
    }

    /**
     * Stream authorized complaint attachment (no arbitrary redirects).
     */
    public function attachment(Request $request, string $id)
    {
        $user = $request->user();
        if (! $user) {
            return ApiResponse::error('Unauthenticated.', 401);
        }

        $complaint = DB::table('user_complaints')
            ->where(function ($q) use ($id): void {
                $q->where('id', $id)->orWhere('complaint_code', $id);
            })
            ->first();

        if (! $complaint) {
            return ApiResponse::error('Attachment not found.', 404);
        }

        if (! $this->canAccessComplaint($user, $complaint)) {
            return ApiResponse::error('Unauthorized access to this complaint attachment.', 403, null, 'FORBIDDEN');
        }

        $safeFilename = $this->sanitizeFilename($complaint->attachment_name ?? null, 'complaint_attachment.jpg');
        $systemLogs = $complaint->system_logs ? json_decode($complaint->system_logs, true) : [];
        $storedPath = is_array($systemLogs) ? (string) ($systemLogs['_attachment_storage_path'] ?? '') : '';
        $storedDisk = is_array($systemLogs) ? (string) ($systemLogs['_attachment_disk'] ?? 'private') : 'private';

        if ($storedPath !== '' && preg_match('/^complaints\/[A-Za-z0-9._-]+$/', $storedPath)) {
            $disk = in_array($storedDisk, ['private', 'public'], true) ? $storedDisk : 'private';
            if (Storage::disk($disk)->exists($storedPath)) {
                return Storage::disk($disk)->response($storedPath, $safeFilename, [
                    'Cache-Control' => 'private, no-store, max-age=0',
                    'X-Content-Type-Options' => 'nosniff',
                    'Content-Disposition' => 'inline; filename="'.$safeFilename.'"',
                ]);
            }
        }

        if (! empty($complaint->attachment_data)) {
            $data = (string) $complaint->attachment_data;
            $mime = 'image/jpeg';
            if (preg_match('/^data:(image\/(?:jpeg|jpg|png|webp));base64,/', $data, $matches)) {
                $mime = $matches[1] === 'image/jpg' ? 'image/jpeg' : $matches[1];
                $data = substr($data, strlen($matches[0]));
            }
            $binary = base64_decode($data, true);
            if ($binary !== false && $binary !== '') {
                return response($binary, 200, [
                    'Content-Type' => $mime,
                    'Cache-Control' => 'private, no-store, max-age=0',
                    'X-Content-Type-Options' => 'nosniff',
                    'Content-Disposition' => 'inline; filename="'.$safeFilename.'"',
                ]);
            }
        }

        // Legacy relative local path support only (strictly reject external URLs / redirects).
        $rawUrl = trim((string) ($complaint->attachment_url ?? ''));
        if ($rawUrl !== '' && preg_match('/^\/?(?:storage\/)?(complaints\/[A-Za-z0-9._-]+)$/', $rawUrl, $pathMatch)) {
            $legacyPath = $pathMatch[1];
            foreach (['private', 'public'] as $disk) {
                if (Storage::disk($disk)->exists($legacyPath)) {
                    return Storage::disk($disk)->response($legacyPath, $safeFilename, [
                        'Cache-Control' => 'private, no-store, max-age=0',
                        'X-Content-Type-Options' => 'nosniff',
                        'Content-Disposition' => 'inline; filename="'.$safeFilename.'"',
                    ]);
                }
            }
        }

        return ApiResponse::error('Attachment not found.', 404);
    }
}
