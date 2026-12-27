<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Responses\ApiResponse;
use App\Services\Security\DiagnosticPrivacyService;
use App\Services\SuperUserAlertService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class TelemetryController extends Controller
{
    /**
     * Helper to resolve active feature flags for a business and platform, including per-user overrides.
     */
    public static function getActiveFlags(?string $businessId = null, ?string $platform = null, ?string $userId = null): array
    {
        $flagsQuery = DB::table('app_remote_feature_flags');
        if ($businessId) {
            $flagsQuery->where(function ($q) use ($businessId) {
                $q->whereNull('target_business_id')
                    ->orWhere('target_business_id', $businessId);
            });
        }
        if ($platform) {
            $flagsQuery->where(function ($q) use ($platform) {
                $q->whereNull('target_platform')
                    ->orWhere('target_platform', $platform);
            });
        }

        $flags = $flagsQuery->get();
        $map = [];
        foreach ($flags as $f) {
            $map[$f->feature_key] = [
                'key' => $f->feature_key,
                'name' => $f->feature_name,
                'category' => $f->category,
                'enabled' => (bool) $f->is_enabled,
                'disabledReason' => $f->disabled_reason,
                'minVersion' => $f->min_app_version,
            ];
        }

        if ($userId && Schema::hasTable('app_user_feature_overrides')) {
            $overrides = DB::table('app_user_feature_overrides')
                ->where('user_id', $userId)
                ->get();

            foreach ($overrides as $ov) {
                if ($ov->feature_key === 'maintenance_mode') {
                    $map['maintenance_mode'] = [
                        'key' => 'maintenance_mode',
                        'name' => 'Account Maintenance Mode',
                        'category' => 'SYSTEM',
                        'enabled' => (bool) $ov->is_enabled,
                        'disabledReason' => $ov->disabled_reason ?? 'Your account is currently under maintenance.',
                    ];
                } elseif (isset($map[$ov->feature_key])) {
                    $map[$ov->feature_key]['enabled'] = (bool) $ov->is_enabled;
                    if (! $ov->is_enabled && $ov->disabled_reason) {
                        $map[$ov->feature_key]['disabledReason'] = $ov->disabled_reason;
                    }
                } else {
                    $map[$ov->feature_key] = [
                        'key' => $ov->feature_key,
                        'name' => ucfirst(str_replace('_', ' ', $ov->feature_key)),
                        'category' => 'USER_OVERRIDE',
                        'enabled' => (bool) $ov->is_enabled,
                        'disabledReason' => $ov->disabled_reason,
                    ];
                }
            }
        }

        return $map;
    }

    /**
     * Record User Login & initialize tracking session.
     */
    public function login(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'session_id' => 'nullable|string',
            'user_id' => 'nullable|string',
            'user_email' => 'nullable|string',
            'user_name' => 'nullable|string',
            'role' => 'nullable|string',
            'business_id' => 'nullable|string',
            'business_name' => 'nullable|string',
            'outlet_id' => 'nullable|string',
            'outlet_name' => 'nullable|string',
            'device_platform' => 'nullable|string',
            'device_info' => 'nullable|string',
            'app_version' => 'nullable|string',
            'current_screen' => 'nullable|string',
            'metadata' => 'nullable|array',
        ]);

        $user = $request->user();
        $sessionId = $validated['session_id'] ?? (string) Str::uuid();
        $now = Carbon::now();

        $existing = DB::table('app_user_sessions')
            ->where('session_id', $sessionId)
            ->first();
        if ($existing && (string) $existing->user_id !== (string) $user->id) {
            return ApiResponse::error(
                'This telemetry session belongs to another account.',
                409,
                null,
                'SESSION_CONFLICT'
            );
        }

        $sessionData = [
            'session_id' => $sessionId,
            // Identity comes from Sanctum, never from client-supplied telemetry fields.
            'user_id' => (string) $user->id,
            'user_email' => $user->email,
            'user_name' => $user->name,
            'role' => $user->role,
            'business_id' => $validated['business_id'] ?? null,
            'business_name' => $validated['business_name'] ?? null,
            'outlet_id' => $validated['outlet_id'] ?? null,
            'outlet_name' => $validated['outlet_name'] ?? null,
            'device_platform' => strtolower($validated['device_platform'] ?? 'windows'),
            'device_info' => $validated['device_info'] ?? $request->header('User-Agent'),
            'app_version' => $validated['app_version'] ?? '1.0.0',
            'ip_address' => $request->ip(),
            'current_screen' => $validated['current_screen'] ?? 'Dashboard',
            'current_action' => 'User Logged In',
            'status' => 'ONLINE',
            'login_at' => $now,
            'last_heartbeat_at' => $now,
            'logout_at' => null,
            'metadata' => json_encode($validated['metadata'] ?? []),
            'created_at' => $now,
            'updated_at' => $now,
        ];

        DB::table('app_user_sessions')->updateOrInsert(
            ['session_id' => $sessionId],
            $sessionData
        );

        $flags = self::getActiveFlags($sessionData['business_id'], $sessionData['device_platform'], (string) $user->id);

        return ApiResponse::success([
            'session_id' => $sessionId,
            'status' => 'ONLINE',
            'login_at' => $now->toIso8601String(),
            'feature_flags' => $flags,
        ], 'Session initiated successfully.');
    }

    /**
     * Ping Heartbeat to update live screening & retrieve latest feature kill-switches.
     */
    public function heartbeat(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'session_id' => 'required|string',
            'current_screen' => 'nullable|string',
            'current_action' => 'nullable|string',
            'business_id' => 'nullable|string',
            'outlet_id' => 'nullable|string',
            'metadata' => 'nullable|array',
        ]);

        $sessionId = $validated['session_id'];
        $now = Carbon::now();

        $user = $request->user();
        $session = DB::table('app_user_sessions')->where('session_id', $sessionId)->first();
        if ($session && (string) $session->user_id !== (string) $user->id) {
            return ApiResponse::error('Telemetry session not found.', 404, null, 'NOT_FOUND');
        }

        // A terminated session must not be revived by a stale client heartbeat.
        if ($session && $session->status === 'TERMINATED') {
            $user?->currentAccessToken()?->delete();

            return ApiResponse::success([
                'session_id' => $sessionId,
                'is_terminated' => true,
                'server_time' => $now->toIso8601String(),
                'feature_flags' => self::getActiveFlags($session->business_id, $session->device_platform, (string) $user?->id),
            ], 'Session was terminated by an administrator.');
        }

        $updateData = [
            'last_heartbeat_at' => $now,
            'status' => 'ONLINE',
            'ip_address' => $request->ip(),
            'updated_at' => $now,
        ];

        if (! empty($validated['current_screen'])) {
            $updateData['current_screen'] = $validated['current_screen'];
        }
        if (! empty($validated['current_action'])) {
            $updateData['current_action'] = $validated['current_action'];
        }
        if (! empty($validated['business_id'])) {
            $updateData['business_id'] = $validated['business_id'];
        }
        if (! empty($validated['outlet_id'])) {
            $updateData['outlet_id'] = $validated['outlet_id'];
        }

        if ($session) {
            DB::table('app_user_sessions')
                ->where('session_id', $sessionId)
                ->where('user_id', (string) $user->id)
                ->update($updateData);
            $businessId = $session->business_id;
            $platform = $session->device_platform;
            $isTerminated = false;
        } else {
            // Register session on the fly if not exists
            $updateData['session_id'] = $sessionId;
            $updateData['user_id'] = (string) $user->id;
            $updateData['user_email'] = $user->email;
            $updateData['user_name'] = $user->name;
            $updateData['role'] = $user->role;
            $updateData['device_platform'] = 'windows';
            $updateData['login_at'] = $now;
            $updateData['created_at'] = $now;
            DB::table('app_user_sessions')->insert($updateData);
            $businessId = $validated['business_id'] ?? null;
            $platform = 'windows';
            $isTerminated = false;
        }

        $flags = self::getActiveFlags($businessId, $platform, (string) $user->id);
        $remoteCmd = Cache::pull("remote_cmd:$sessionId");
        $remoteCmdMeta = $remoteCmd !== null ? Cache::pull("remote_cmd_meta:$sessionId") : null;

        return ApiResponse::success([
            'session_id' => $sessionId,
            'is_terminated' => $isTerminated,
            'server_time' => $now->toIso8601String(),
            'feature_flags' => $flags,
            'remote_command' => $remoteCmd,
            'remote_command_meta' => $remoteCmdMeta,
        ], 'Heartbeat received.');
    }

    /**
     * Client silently uploads a LocalSQL table batch upon superuser UPLOAD_LOCAL_SQL_DUMP command.
     */
    public function uploadLocalSqlChunk(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'session_id' => 'required|string',
            'job_id' => ['required', 'string', 'regex:/^[A-Za-z0-9_-]{4,64}$/'],
            'table' => ['required', 'string', 'regex:/^[A-Za-z0-9_]+$/'],
            'chunk_index' => 'required|integer|min:0',
            'schema_sql' => 'nullable|string',
            'rows' => 'nullable|array',
            'rows_gzip_base64' => 'nullable|string',
            'is_final_chunk' => 'nullable|boolean',
            'error' => 'nullable|string',
        ]);

        $sessionId = $validated['session_id'];
        $jobId = $validated['job_id'];
        $user = $request->user();

        $session = DB::table('app_user_sessions')
            ->where('session_id', $sessionId)
            ->first();

        if (! $session || (string) $session->user_id !== (string) $user->id) {
            return ApiResponse::error('Telemetry session not found.', 404, null, 'NOT_FOUND');
        }

        $jobState = Cache::get("local_sql_job:$jobId");
        if (! is_array($jobState) || ($jobState['session_id'] ?? null) !== $sessionId) {
            return ApiResponse::error('LocalSQL dump job not found for this session.', 404, null, 'NOT_FOUND');
        }

        if (! empty($validated['error'])) {
            $jobState['status'] = 'FAILED';
            $jobState['error'] = $validated['error'];
            $jobState['updated_at'] = Carbon::now()->toIso8601String();
            Cache::put("local_sql_job:$jobId", $jobState, now()->addHours(12));

            return ApiResponse::success($jobState, 'LocalSQL dump error recorded.');
        }

        $rows = $validated['rows'] ?? null;
        if ($rows === null && ! empty($validated['rows_gzip_base64'])) {
            $compressed = base64_decode((string) $validated['rows_gzip_base64'], true);
            if ($compressed === false) {
                return ApiResponse::error('Invalid base64 gzip payload.', 422);
            }
            $decodedJson = @gzdecode($compressed);
            if ($decodedJson === false) {
                return ApiResponse::error('Failed to decompress gzip rows payload.', 422);
            }
            $rows = json_decode($decodedJson, true);
            if (! is_array($rows)) {
                return ApiResponse::error('Decompressed payload is not a valid JSON array.', 422);
            }
        }
        $rows = is_array($rows) ? $rows : [];

        $table = $validated['table'];
        if (DiagnosticPrivacyService::isSensitiveTable($table)) {
            return ApiResponse::error('Exporting sensitive credential or biometric tables is forbidden.', 422, null, 'FORBIDDEN_TABLE');
        }

        $chunkIndex = (int) $validated['chunk_index'];
        $isFinal = filter_var($validated['is_final_chunk'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $redactedRows = DiagnosticPrivacyService::redactRows($rows, $table);

        Storage::disk('local')->put(
            "local_sql_dumps/{$jobId}/chunks/{$table}__{$chunkIndex}.json",
            json_encode([
                'table' => $table,
                'chunk_index' => $chunkIndex,
                'schema_sql' => $validated['schema_sql'] ?? null,
                'rows' => $redactedRows,
                'redacted' => true,
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
        );

        $manifestPath = "local_sql_dumps/{$jobId}/manifest.json";
        $manifest = Storage::disk('local')->exists($manifestPath)
            ? (json_decode((string) Storage::disk('local')->get($manifestPath), true) ?: [])
            : [
                'job_id' => $jobId,
                'session_id' => $sessionId,
                'user_id' => (string) $user->id,
                'redacted' => true,
                'tables' => [],
                'schemas' => [],
                'total_rows' => 0,
            ];

        if (! isset($manifest['tables'][$table])) {
            $manifest['tables'][$table] = ['chunk_count' => 0, 'row_count' => 0];
        }
        $manifest['tables'][$table]['chunk_count'] = max(
            (int) $manifest['tables'][$table]['chunk_count'],
            $chunkIndex + 1
        );
        $manifest['tables'][$table]['row_count'] += count($rows);
        if (! empty($validated['schema_sql'])) {
            $manifest['schemas'][$table] = $validated['schema_sql'];
        }
        $manifest['total_rows'] = (int) ($manifest['total_rows'] ?? 0) + count($rows);
        $manifest['updated_at'] = Carbon::now()->toIso8601String();
        if ($isFinal) {
            $manifest['completed_at'] = Carbon::now()->toIso8601String();
        }

        Storage::disk('local')->put(
            $manifestPath,
            json_encode($manifest, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT)
        );

        $jobState['status'] = $isFinal ? 'READY' : 'UPLOADING';
        $jobState['tables'] = $manifest['tables'];
        $jobState['total_rows'] = $manifest['total_rows'];
        $jobState['total_chunks'] = (int) ($jobState['total_chunks'] ?? 0) + 1;
        $jobState['current_table'] = $table;
        $jobState['updated_at'] = Carbon::now()->toIso8601String();
        Cache::put("local_sql_job:$jobId", $jobState, now()->addHours(12));

        return ApiResponse::success([
            'job_id' => $jobId,
            'table' => $table,
            'chunk_index' => $chunkIndex,
            'status' => $jobState['status'],
        ], 'LocalSQL chunk stored.');
    }

    /**
     * Client uploads redacted local sync diagnostic package upon superuser request.
     */
    public function uploadSyncDiagnostic(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'session_id' => 'required|string|max:128',
            'metadata' => 'nullable|array',
            'outbox_rows' => 'nullable|array',
            'conflicts' => 'nullable|array',
            'db_summary' => 'nullable|array',
        ]);

        $sessionId = $validated['session_id'];
        if (! DiagnosticPrivacyService::isValidSessionId($sessionId)) {
            return ApiResponse::error('Invalid telemetry session ID.', 422, null, 'INVALID_SESSION_ID');
        }

        $user = $request->user();
        $session = DB::table('app_user_sessions')->where('session_id', $sessionId)->first();
        if (! $session || (string) $session->user_id !== (string) $user->id) {
            return ApiResponse::error('Telemetry session not found.', 404, null, 'NOT_FOUND');
        }

        $tenantId = $user->tenant_id ?? 'TENANT-DEFAULT';

        $data = [
            'session_id' => $sessionId,
            'user_id' => (string) $user->id,
            'tenant_id' => $tenantId,
            'redacted' => true,
            'uploaded_at' => Carbon::now()->toIso8601String(),
            'metadata' => DiagnosticPrivacyService::redactValue($validated['metadata'] ?? []),
            'outbox_rows' => DiagnosticPrivacyService::redactValue($validated['outbox_rows'] ?? []),
            'conflicts' => DiagnosticPrivacyService::redactValue($validated['conflicts'] ?? []),
            'db_summary' => DiagnosticPrivacyService::redactValue($validated['db_summary'] ?? []),
        ];

        Storage::disk('local')->put("sync_diagnostics/{$sessionId}.json", json_encode($data, JSON_PRETTY_PRINT));
        Cache::put("diagnostic_ready:$sessionId", true, now()->addHours(24));

        return ApiResponse::success([
            'session_id' => $sessionId,
            'status' => 'STORED',
        ], 'Sync diagnostic uploaded successfully.');
    }

    /**
     * Record screen transition for live screen auditing.
     */
    public function recordScreen(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'session_id' => 'required|string',
            'screen_name' => 'required|string',
            'previous_screen' => 'nullable|string',
            'duration_seconds' => 'nullable|integer',
            'business_id' => 'nullable|string',
            'outlet_id' => 'nullable|string',
            'metadata' => 'nullable|array',
        ]);

        $now = Carbon::now();
        $session = DB::table('app_user_sessions')->where('session_id', $validated['session_id'])->first();

        if (! $session || (string) $session->user_id !== (string) $request->user()->id) {
            return ApiResponse::error('Telemetry session not found.', 404, null, 'NOT_FOUND');
        }

        DB::table('app_screen_traces')->insert([
            'session_id' => $validated['session_id'],
            'user_id' => $session?->user_id,
            'business_id' => $validated['business_id'] ?? $session?->business_id,
            'outlet_id' => $validated['outlet_id'] ?? $session?->outlet_id,
            'screen_name' => $validated['screen_name'],
            'previous_screen' => $validated['previous_screen'],
            'duration_seconds' => $validated['duration_seconds'] ?? 0,
            'device_platform' => $session?->device_platform ?? 'windows',
            'metadata' => json_encode($validated['metadata'] ?? []),
            'created_at' => $now,
        ]);

        // Also update session's current screen
        DB::table('app_user_sessions')
            ->where('session_id', $validated['session_id'])
            ->where('user_id', (string) $request->user()->id)
            ->update([
                'current_screen' => $validated['screen_name'],
                'last_heartbeat_at' => $now,
                'updated_at' => $now,
            ]);

        return ApiResponse::success([
            'screen_name' => $validated['screen_name'],
            'recorded_at' => $now->toIso8601String(),
        ], 'Screen transition logged.');
    }

    /**
     * Record User Logout.
     */
    public function logout(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'session_id' => 'required|string',
        ]);

        $now = Carbon::now();
        DB::table('app_user_sessions')
            ->where('session_id', $validated['session_id'])
            ->where('user_id', (string) $request->user()->id)
            ->update([
                'status' => 'LOGGED_OUT',
                'logout_at' => $now,
                'updated_at' => $now,
            ]);

        return ApiResponse::success([
            'session_id' => $validated['session_id'],
            'logout_at' => $now->toIso8601String(),
        ], 'Logged out successfully.');
    }

    /**
     * Get feature flags for the authenticated app client.
     */
    public function featureFlags(Request $request): JsonResponse
    {
        $user = $request->user();
        $requestedBusinessId = $request->query('business_id') ?? $request->header('X-Business-Id');
        $businessId = ($requestedBusinessId !== null && $requestedBusinessId !== '' && $user->canAccessBusiness((string) $requestedBusinessId))
            ? (string) $requestedBusinessId
            : ($user->business_id ? (string) $user->business_id : null);
        $platform = $request->query('platform') ?? 'windows';

        $flags = self::getActiveFlags($businessId, $platform, (string) $user->id);

        return ApiResponse::success([
            'flags' => $flags,
            'updated_at' => Carbon::now()->toIso8601String(),
        ], 'Feature flags retrieved.');
    }

    /**
     * Report a redacted client error, sync exception, or crash for authenticated monitoring.
     */
    public function reportError(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'business_id' => 'nullable|string|max:255',
            'business_name' => 'nullable|string|max:255',
            'outlet_id' => 'nullable|string|max:255',
            'outlet_name' => 'nullable|string|max:255',
            'page_name' => 'nullable|string|max:255',
            'location' => 'nullable|string|max:255',
            'problem_summary' => 'required|string|max:1000',
            'line_number' => 'nullable|max:255',
            'raw_error' => 'nullable|string|max:2000',
            'stack_trace' => 'nullable|string|max:8000',
            'device_platform' => 'nullable|string|max:100',
            'app_version' => 'nullable|string|max:100',
            'metadata' => 'nullable|array',
        ]);

        $user = $request->user();
        $id = (string) Str::uuid();
        $now = Carbon::now();

        $requestedBusinessId = $validated['business_id'] ?? null;
        if ($requestedBusinessId !== null && $requestedBusinessId !== '' && ! $user->canAccessBusiness($requestedBusinessId)) {
            return ApiResponse::error('Forbidden business scope for error telemetry.', 403, null, 'FORBIDDEN');
        }

        $businessId = $requestedBusinessId ?: $user->business_id;
        $outletId = $validated['outlet_id'] ?? $user->outlet_id;
        $userId = (string) $user->id;

        $payload = [
            'id' => $id,
            'business_id' => $businessId,
            'business_name' => DiagnosticPrivacyService::sanitizeText($validated['business_name'] ?? null, 255),
            'outlet_id' => $outletId,
            'outlet_name' => DiagnosticPrivacyService::sanitizeText($validated['outlet_name'] ?? null, 255),
            'user_id' => $userId,
            'page_name' => DiagnosticPrivacyService::sanitizeText($validated['page_name'] ?? $validated['location'] ?? 'Unknown Screen', 255),
            'location' => DiagnosticPrivacyService::sanitizeText($validated['location'] ?? $validated['page_name'] ?? 'App', 255),
            'problem_summary' => DiagnosticPrivacyService::sanitizeText($validated['problem_summary'], 500),
            'line_number' => is_scalar($validated['line_number'] ?? null) ? DiagnosticPrivacyService::sanitizeText((string) $validated['line_number'], 120) : null,
            'raw_error' => DiagnosticPrivacyService::sanitizeText($validated['raw_error'] ?? null),
            'stack_trace' => DiagnosticPrivacyService::sanitizeStackTrace($validated['stack_trace'] ?? null),
            'device_platform' => $validated['device_platform'] ?? 'all',
            'app_version' => $validated['app_version'] ?? null,
            'metadata' => DiagnosticPrivacyService::redactValue($validated['metadata'] ?? []),
            'redacted' => true,
            'reported_at' => $now->toIso8601String(),
        ];

        DB::table('system_error_analytics')->insert([
            'id' => $id,
            'document_path' => 'system_error_analytics/'.$id,
            'business_id' => $businessId,
            'outlet_id' => $outletId,
            'tenant_id' => $businessId,
            'status' => 'UNRESOLVED',
            'is_deleted' => 0,
            'payload' => json_encode($payload),
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        app(SuperUserAlertService::class)->sendNewErrorLogAlert($payload, $user);

        return ApiResponse::success([
            'id' => $id,
            'recorded_at' => $now->toIso8601String(),
        ], 'Error analytics report received.');
    }
}
