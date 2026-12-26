<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\ReviewDocumentRequest;
use App\Http\Requests\Admin\UpdateUserStatusRequest;
use App\Http\Responses\ApiResponse;
use App\Jobs\SendFcmNotificationJob;
use App\Models\User;
use App\Models\UserDocument;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AdminController extends Controller
{
    /**
     * Update user activation status.
     * Admin can only set ACTIVE if Voter ID (or legacy Aadhaar) and PAN are APPROVED and email is verified.
     */
    public function updateUserStatus(UpdateUserStatusRequest $request, string $id): JsonResponse
    {
        $user = User::findOrFail($id);
        $targetStatus = strtoupper($request->status);
        $isStaff = strtoupper((string) $user->role) === 'STAFF';

        if ($targetStatus === 'ACTIVE') {
            if (! $user->email_verified_at) {
                return ApiResponse::error(
                    'Cannot activate user whose email has not been verified.',
                    422,
                    null,
                    'ACTIVATION_PREREQUISITE_FAILED'
                );
            }

            if (! $isStaff) {
                $voter = $user->voterDocument;
                $aadhaar = $user->aadhaarDocument;
                if ($voter) {
                    if (! $voter->isApproved()) {
                        return ApiResponse::error(
                            'Cannot activate user until their Voter ID card is approved.',
                            422,
                            null,
                            'ACTIVATION_PREREQUISITE_FAILED'
                        );
                    }
                } elseif (! $aadhaar || ! $aadhaar->isApproved()) {
                    return ApiResponse::error(
                        'Cannot activate user until their Voter ID card is approved.',
                        422,
                        null,
                        'ACTIVATION_PREREQUISITE_FAILED'
                    );
                }

                $pan = $user->panDocument;
                if (! $pan || ! $pan->isApproved()) {
                    return ApiResponse::error(
                        'Cannot activate user until their PAN card is approved.',
                        422,
                        null,
                        'ACTIVATION_PREREQUISITE_FAILED'
                    );
                }
            }

            $user->status = 'ACTIVE';
            $user->activated_at = now();
            $user->activated_by = $request->user()->id;
            $user->save();

            SendFcmNotificationJob::dispatch(
                [(string) $user->id],
                null,
                'Account Approved',
                'Your NubiBill account is now active. You can sign in and start billing.',
                [
                    'target_screen' => 'dashboard',
                    'type' => 'account_activated',
                    'user_id' => (string) $user->id,
                ]
            );
        } else {
            // INACTIVE
            $user->status = 'INACTIVE';
            $user->save();

            // Revoke all tokens so user cannot continue sessions
            $user->tokens()->delete();
        }

        if ($isStaff) {
            $this->syncEmployeeRecordStatus((string) $user->id, $targetStatus === 'ACTIVE' ? 'active' : 'inactive');
        }

        return ApiResponse::success(
            $user->toApiArray(),
            "User status updated to {$user->status}."
        );
    }

    private function syncEmployeeRecordStatus(string $userId, string $employeeStatus): void
    {
        if (! Schema::hasTable('employees')) {
            return;
        }

        foreach (DB::table('employees')->where('is_deleted', 0)->get() as $row) {
            $payload = json_decode((string) $row->payload, true) ?: [];
            $rawFields = $payload['fields'] ?? $payload;
            $fields = class_exists(SyncController::class)
                ? SyncController::decodeFields($rawFields)
                : $rawFields;

            if ((string) ($fields['uid'] ?? '') !== $userId) {
                continue;
            }

            $fields['status'] = $employeeStatus;
            $fields['updatedAt'] = now()->toIso8601String();
            $payload['fields'] = $fields;

            DB::table('employees')->where('id', $row->id)->update([
                'status' => $employeeStatus,
                'updated_at' => now(),
                'payload' => json_encode($payload),
            ]);
        }
    }

    /**
     * Review a user document (Approve or Reject).
     */
    public function reviewDocument(ReviewDocumentRequest $request, string $userId, string $docId): JsonResponse
    {
        $document = UserDocument::where('user_id', $userId)->where('id', $docId)->firstOrFail();
        $status = strtoupper($request->status);

        $document->status = $status;
        $document->reviewed_by = $request->user()->id;
        $document->reviewed_at = now();

        if ($status === 'REJECTED') {
            $document->reject_reason = $request->reject_reason;
        } else {
            $document->reject_reason = null;
        }

        // Store document number if provided
        if ($request->filled('number')) {
            $number = (string) $request->number;
            if ($document->type === 'AADHAAR') {
                // Rule: Do NOT store the full Aadhaar number; at most the last 4 digits
                $clean = preg_replace('/\D/', '', $number);
                $last4 = substr($clean, -4);
                $document->number_encrypted = 'XXXX-XXXX-'.$last4;
            } else {
                // Rule: Encrypt PAN number if stored (handled by encrypted cast on model)
                $document->number_encrypted = trim($number);
            }
        }

        $document->save();

        $docLabel = strtoupper((string) $document->type);
        $pushTitle = $status === 'APPROVED'
            ? "{$docLabel} Document Approved"
            : "{$docLabel} Document Rejected";
        $pushBody = $status === 'APPROVED'
            ? "Your {$docLabel} verification document has been approved."
            : ('Your '.$docLabel.' document was rejected'.($document->reject_reason ? ": {$document->reject_reason}" : '. Please re-upload.'));

        SendFcmNotificationJob::dispatch(
            [(string) $document->user_id],
            null,
            $pushTitle,
            $pushBody,
            [
                'target_screen' => 'kyc_status',
                'type' => 'kyc_review',
                'document_type' => $docLabel,
                'status' => $status,
            ]
        );

        return ApiResponse::success(
            $document,
            "Document marked as {$status}."
        );
    }

    /**
     * Stream user document file securely from private disk.
     */
    public function streamDocumentFile(Request $request, string $userId, string $docId): StreamedResponse|JsonResponse
    {
        $document = UserDocument::where('user_id', $userId)->where('id', $docId)->firstOrFail();

        if (! Storage::disk('private')->exists($document->file_path)) {
            return ApiResponse::error('Document file not found on server.', 404, null, 'FILE_NOT_FOUND');
        }

        return Storage::disk('private')->response($document->file_path);
    }
}
