<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Responses\ApiResponse;
use App\Models\User;
use App\Services\DataTransfer\MySqlExportService;
use App\Services\DataTransfer\MySqlImportService;
use App\Services\MasterDataAuditService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class SuperUserDataTransferController extends Controller
{
    public function __construct(
        private readonly MySqlExportService $exportService,
        private readonly MySqlImportService $importService,
        private readonly MasterDataAuditService $auditService = new MasterDataAuditService,
    ) {}

    private function recordAudit(string $module, string $recordId, string $action, ?array $details = null): void
    {
        try {
            if (Schema::hasTable('audit_logs')) {
                $this->auditService->log($module, $recordId, $action, null, $details);
            }
        } catch (\Throwable) {
            // Never block transfer if optional audit table is unavailable in minimal test fixtures
        }
    }

    private function ensurePlatformSuperUser(Request $request): ?JsonResponse
    {
        $actor = $request->user();
        if (! $actor instanceof User || ! $actor->isPlatformSuperUser()) {
            return ApiResponse::error('Platform SuperUser authorization is required for data transfer operations.', 403, null, 'FORBIDDEN');
        }

        return null;
    }

    /**
     * List users (paginated) with their online session status for Data Backup & Restore.
     */
    public function users(Request $request): JsonResponse
    {
        if ($denied = $this->ensurePlatformSuperUser($request)) {
            return $denied;
        }
        $search = strtolower(trim((string) $request->query('search', '')));
        $roleFilter = strtoupper((string) $request->query('role', 'ALL'));
        $onlineOnly = filter_var($request->query('online_only', false), FILTER_VALIDATE_BOOLEAN);
        $page = max(1, (int) $request->query('page', 1));
        $perPage = min(max((int) $request->query('per_page', 50), 1), 200);

        $onlineThreshold = Carbon::now()->subMinutes(3);
        $onlineSessionsByUser = [];
        if (Schema::hasTable('app_user_sessions')) {
            $sessions = DB::table('app_user_sessions')
                ->where('status', '!=', 'LOGGED_OUT')
                ->where('last_heartbeat_at', '>=', $onlineThreshold)
                ->orderByDesc('last_heartbeat_at')
                ->get();

            foreach ($sessions as $s) {
                $uid = (string) ($s->user_id ?? '');
                if ($uid !== '' && ! isset($onlineSessionsByUser[$uid])) {
                    $onlineSessionsByUser[$uid] = [
                        'session_id' => (string) $s->session_id,
                        'platform' => (string) ($s->device_platform ?? 'windows'),
                        'business_id' => $s->business_id,
                        'business_name' => $s->business_name,
                        'outlet_name' => $s->outlet_name,
                        'current_screen' => $s->current_screen,
                        'last_heartbeat_at' => $s->last_heartbeat_at
                            ? Carbon::parse($s->last_heartbeat_at)->toIso8601String()
                            : null,
                    ];
                }
            }
        }

        $query = User::withTrashed()
            ->whereRaw('UPPER(role) NOT IN (?, ?, ?, ?)', ['ADMIN', 'SUPER_ADMIN', 'DEVELOPER', 'SUPER_USER']);

        if ($roleFilter === 'OWNERS') {
            $query->whereRaw('UPPER(role) != ?', ['STAFF']);
        } elseif ($roleFilter === 'STAFF') {
            $query->whereRaw('UPPER(role) = ?', ['STAFF']);
        }

        if ($onlineOnly) {
            $onlineUserIds = array_keys($onlineSessionsByUser);
            if ($onlineUserIds === []) {
                return ApiResponse::success([
                    'users' => [],
                    'pagination' => [
                        'current_page' => $page,
                        'per_page' => $perPage,
                        'total' => 0,
                        'last_page' => 1,
                    ],
                ], 'No online users.');
            }
            $query->whereIn('id', $onlineUserIds);
        }

        if ($search !== '') {
            $like = "%{$search}%";
            $query->where(function ($q) use ($like): void {
                $q->whereRaw('LOWER(name) LIKE ?', [$like])
                    ->orWhereRaw('LOWER(email) LIKE ?', [$like])
                    ->orWhere('phone', 'like', $like)
                    ->orWhere('id', 'like', $like);
            });
        }

        $paginator = $query->orderBy('created_at', 'desc')->paginate($perPage, ['*'], 'page', $page);

        $items = collect($paginator->items())->map(function (User $u) use ($onlineSessionsByUser): array {
            $uid = (string) $u->id;
            $live = $onlineSessionsByUser[$uid] ?? null;

            return [
                'id' => $uid,
                'name' => $u->name,
                'email' => $u->email,
                'phone' => $u->phone,
                'role' => strtoupper((string) ($u->role ?? 'USER')),
                'status' => strtoupper((string) ($u->status ?? 'INACTIVE')),
                'business_id' => $u->business_id ? (string) $u->business_id : null,
                'is_online' => $live !== null,
                'online_session' => $live,
            ];
        })->values()->all();

        return ApiResponse::success([
            'users' => $items,
            'pagination' => [
                'current_page' => $paginator->currentPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'last_page' => $paginator->lastPage(),
            ],
        ], 'Data transfer users retrieved.');
    }

    /**
     * Build table manifest and row estimates before starting a batched export.
     */
    public function manifest(Request $request): JsonResponse
    {
        if ($denied = $this->ensurePlatformSuperUser($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'scope' => 'required|in:user,whole_db',
            'user_id' => 'required_if:scope,user|nullable|string',
            'include_global' => 'nullable|boolean',
            'include_system_tables' => 'nullable|boolean',
            'include_staff_business' => 'nullable|boolean',
            'include_empty' => 'nullable|boolean',
        ]);

        try {
            $manifest = $this->exportService->buildManifest(
                $validated['scope'],
                $validated['user_id'] ?? null,
                [
                    'include_global' => filter_var($validated['include_global'] ?? false, FILTER_VALIDATE_BOOLEAN),
                    'include_system_tables' => filter_var($validated['include_system_tables'] ?? false, FILTER_VALIDATE_BOOLEAN),
                    'include_staff_business' => filter_var($validated['include_staff_business'] ?? false, FILTER_VALIDATE_BOOLEAN),
                    'include_empty' => array_key_exists('include_empty', $validated)
                        ? filter_var($validated['include_empty'], FILTER_VALIDATE_BOOLEAN)
                        : ($validated['scope'] === 'whole_db'),
                ],
            );

            $this->recordAudit('data_transfer_manifest', (string) ($validated['user_id'] ?? $validated['scope']), 'EXPORT_MANIFEST', [
                'scope' => $validated['scope'],
                'total_tables' => $manifest['total_tables'] ?? 0,
                'total_rows' => $manifest['total_rows'] ?? 0,
            ]);

            return ApiResponse::success($manifest, 'Export manifest generated.');
        } catch (\Throwable $e) {
            return ApiResponse::error('Failed to build export manifest: '.$e->getMessage(), 422);
        }
    }

    /**
     * Fetch one bounded chunk of rows from a table in JSON or SQL format.
     */
    public function exportChunk(Request $request): JsonResponse
    {
        if ($denied = $this->ensurePlatformSuperUser($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'scope' => 'required|in:user,whole_db',
            'user_id' => 'required_if:scope,user|nullable|string',
            'table' => ['required', 'string', 'regex:/^[A-Za-z0-9_]+$/'],
            'format' => 'required|in:json,sql',
            'after_cursor' => 'nullable|string',
            'offset' => 'nullable|integer|min:0',
            'batch_size' => 'nullable|integer|min:1|max:2000',
            'include_schema' => 'nullable|boolean',
            'redact_secrets' => 'nullable',
            'sql_mode' => 'nullable|in:UPSERT,REPLACE,INSERT_IGNORE',
            'include_global' => 'nullable|boolean',
            'include_system_tables' => 'nullable|boolean',
            'include_staff_business' => 'nullable|boolean',
        ]);

        try {
            $chunk = $this->exportService->exportChunk(
                scope: $validated['scope'],
                userId: $validated['user_id'] ?? null,
                table: $validated['table'],
                format: $validated['format'],
                afterCursor: $validated['after_cursor'] ?? null,
                offset: (int) ($validated['offset'] ?? 0),
                batchSize: (int) ($validated['batch_size'] ?? 500),
                options: [
                    'include_schema' => filter_var($validated['include_schema'] ?? true, FILTER_VALIDATE_BOOLEAN),
                    // Force server-side secret redaction regardless of any caller-supplied redact_secrets flag.
                    'redact_secrets' => true,
                    'sql_mode' => $validated['sql_mode'] ?? 'UPSERT',
                    'include_global' => filter_var($validated['include_global'] ?? true, FILTER_VALIDATE_BOOLEAN),
                    'include_system_tables' => filter_var($validated['include_system_tables'] ?? true, FILTER_VALIDATE_BOOLEAN),
                    'include_staff_business' => filter_var($validated['include_staff_business'] ?? false, FILTER_VALIDATE_BOOLEAN),
                ],
            );

            return ApiResponse::success($chunk, 'Export chunk fetched.');
        } catch (\Throwable $e) {
            return ApiResponse::error('Failed to export chunk: '.$e->getMessage(), 422);
        }
    }

    /**
     * Optional destructive pre-flight step for whole-DB clean replace restore.
     */
    public function importPrepare(Request $request): JsonResponse
    {
        if ($denied = $this->ensurePlatformSuperUser($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'scope' => 'required|in:whole_db',
            'mode' => 'required|in:merge,clean_replace',
            'confirm_phrase' => 'nullable|string',
            'tables' => 'nullable|array',
            'tables.*' => 'string',
            'include_system_tables' => 'nullable|boolean',
        ]);

        if ($validated['mode'] === 'merge') {
            return ApiResponse::success(['cleared_tables' => 0], 'Merge mode selected; no tables cleared.');
        }

        if (trim((string) ($validated['confirm_phrase'] ?? '')) !== 'RESTORE WHOLE DB') {
            return ApiResponse::error('Clean replace requires exact confirmation phrase: RESTORE WHOLE DB', 422);
        }

        try {
            $result = $this->importService->prepareCleanRestore(
                $validated['tables'] ?? null,
                filter_var($validated['include_system_tables'] ?? false, FILTER_VALIDATE_BOOLEAN),
            );

            $this->recordAudit('data_transfer_import', 'whole_db', 'CLEAN_RESTORE_PREPARE', [
                'cleared_tables' => $result['cleared_tables'] ?? 0,
            ]);

            return ApiResponse::success($result, 'Target tables cleared for clean restore.');
        } catch (\Throwable $e) {
            return ApiResponse::error('Failed to prepare clean restore: '.$e->getMessage(), 422);
        }
    }

    /**
     * Import one batch of JSON rows or SQL statements into MySQL.
     */
    public function importChunk(Request $request): JsonResponse
    {
        if ($denied = $this->ensurePlatformSuperUser($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'scope' => 'required|in:user,whole_db',
            'target_user_id' => 'required_if:scope,user|nullable|string',
            'format' => 'required|in:json,sql',
            'table' => ['required_if:format,json', 'nullable', 'string', 'regex:/^[A-Za-z0-9_]+$/'],
            'rows' => 'required_if:format,json|nullable|array',
            'statements' => 'required_if:format,sql|nullable|array',
            'statements.*' => 'string',
            'foreign_row_policy' => 'nullable|in:skip,fail',
            'include_staff_business' => 'nullable|boolean',
        ]);

        try {
            $options = [
                'foreign_row_policy' => $validated['foreign_row_policy'] ?? 'skip',
                'include_staff_business' => filter_var($validated['include_staff_business'] ?? true, FILTER_VALIDATE_BOOLEAN),
            ];

            if ($validated['format'] === 'json') {
                $result = $this->importService->importJsonChunk(
                    scope: $validated['scope'],
                    targetUserId: $validated['target_user_id'] ?? null,
                    table: (string) $validated['table'],
                    rows: $validated['rows'] ?? [],
                    options: $options,
                );
            } else {
                $result = $this->importService->importSqlChunk(
                    scope: $validated['scope'],
                    targetUserId: $validated['target_user_id'] ?? null,
                    statements: $validated['statements'] ?? [],
                    options: $options,
                );
            }

            $this->recordAudit('data_transfer_import', (string) ($validated['target_user_id'] ?? $validated['table'] ?? $validated['scope']), 'IMPORT_CHUNK', [
                'scope' => $validated['scope'],
                'format' => $validated['format'],
                'processed' => $result['processed'] ?? $result['processed_rows'] ?? 0,
            ]);

            return ApiResponse::success($result, 'Import chunk processed.');
        } catch (\Throwable $e) {
            return ApiResponse::error('Failed to import chunk: '.$e->getMessage(), 422);
        }
    }

    /**
     * Request an online client session to dump and upload its LocalSQL (SQLite) database in batches.
     */
    public function requestLocalSqlDump(Request $request, string $sessionId): JsonResponse
    {
        if ($denied = $this->ensurePlatformSuperUser($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'batch_size' => 'nullable|integer|min:50|max:1500',
            'include_catalogue' => 'nullable|boolean',
        ]);

        $session = Schema::hasTable('app_user_sessions')
            ? DB::table('app_user_sessions')->where('session_id', $sessionId)->first()
            : null;

        if (! $session) {
            return ApiResponse::error('Session not found.', 404, null, 'NOT_FOUND');
        }
        if (strtoupper((string) ($session->status ?? '')) === 'LOGGED_OUT') {
            return ApiResponse::error('User session is logged out and cannot receive remote commands.', 422);
        }

        $jobId = 'LSQL-'.strtoupper(Str::random(12));
        $batchSize = (int) ($validated['batch_size'] ?? 500);
        $includeCatalogue = filter_var($validated['include_catalogue'] ?? true, FILTER_VALIDATE_BOOLEAN);

        $jobState = [
            'job_id' => $jobId,
            'session_id' => $sessionId,
            'user_id' => (string) $session->user_id,
            'user_name' => $session->user_name ?? null,
            'user_email' => $session->user_email ?? null,
            'business_name' => $session->business_name ?? null,
            'status' => 'WAITING_CLIENT',
            'batch_size' => $batchSize,
            'include_catalogue' => $includeCatalogue,
            'tables' => [],
            'total_rows' => 0,
            'total_chunks' => 0,
            'created_at' => Carbon::now()->toIso8601String(),
            'updated_at' => Carbon::now()->toIso8601String(),
            'error' => null,
        ];

        Cache::put("local_sql_job:$jobId", $jobState, now()->addHours(12));
        Cache::put("remote_cmd:$sessionId", 'UPLOAD_LOCAL_SQL_DUMP', now()->addMinutes(15));
        Cache::put("remote_cmd_meta:$sessionId", [
            'job_id' => $jobId,
            'batch_size' => $batchSize,
            'include_catalogue' => $includeCatalogue,
        ], now()->addMinutes(15));

        $this->recordAudit('local_sql_dump', $jobId, 'REQUEST', [
            'session_id' => $sessionId,
            'target_user_id' => (string) $session->user_id,
        ]);

        return ApiResponse::success($jobState, 'LocalSQL dump requested from online client.');
    }

    /**
     * Poll client upload progress for a LocalSQL dump job.
     */
    public function localSqlStatus(Request $request, string $jobId): JsonResponse
    {
        if ($denied = $this->ensurePlatformSuperUser($request)) {
            return $denied;
        }

        if (! $this->isValidJobId($jobId)) {
            return ApiResponse::error('Invalid job ID.', 422);
        }

        $jobState = Cache::get("local_sql_job:$jobId");
        if (! is_array($jobState)) {
            return ApiResponse::error('LocalSQL dump job not found or expired.', 404, null, 'NOT_FOUND');
        }

        return ApiResponse::success($jobState, 'LocalSQL job status retrieved.');
    }

    /**
     * Download manifest or a single chunk from an uploaded LocalSQL dump in JSON or SQL format.
     */
    public function downloadLocalSql(Request $request, string $jobId): JsonResponse
    {
        if ($denied = $this->ensurePlatformSuperUser($request)) {
            return $denied;
        }

        if (! $this->isValidJobId($jobId)) {
            return ApiResponse::error('Invalid job ID.', 422);
        }

        $validated = $request->validate([
            'format' => 'nullable|in:json,sql_sqlite,sql_mysql',
            'table' => ['nullable', 'string', 'regex:/^[A-Za-z0-9_]+$/'],
            'chunk_index' => 'nullable|integer|min:0',
        ]);

        $format = $validated['format'] ?? 'json';
        $manifestPath = "local_sql_dumps/{$jobId}/manifest.json";
        if (! Storage::disk('local')->exists($manifestPath)) {
            return ApiResponse::error('LocalSQL dump is not ready yet.', 404, null, 'NOT_FOUND');
        }

        $manifest = json_decode((string) Storage::disk('local')->get($manifestPath), true) ?: [];

        if (empty($validated['table'])) {
            $this->recordAudit('local_sql_dump', $jobId, 'LOCAL_SQL_MANIFEST_FETCH', [
                'format' => $format,
            ]);

            return ApiResponse::success([
                'job_id' => $jobId,
                'manifest' => $manifest,
            ], 'LocalSQL dump manifest retrieved.');
        }

        $table = (string) $validated['table'];
        $chunkIndex = (int) ($validated['chunk_index'] ?? 0);
        $chunkPath = "local_sql_dumps/{$jobId}/chunks/{$table}__{$chunkIndex}.json";

        if (! Storage::disk('local')->exists($chunkPath)) {
            return ApiResponse::error("Chunk {$chunkIndex} for table {$table} not found.", 404, null, 'NOT_FOUND');
        }

        $chunkData = json_decode((string) Storage::disk('local')->get($chunkPath), true) ?: [];
        $rows = $chunkData['rows'] ?? [];
        $schemaSql = $chunkIndex === 0 ? ($manifest['schemas'][$table] ?? $chunkData['schema_sql'] ?? null) : null;

        if ($format === 'json') {
            return ApiResponse::success([
                'job_id' => $jobId,
                'table' => $table,
                'chunk_index' => $chunkIndex,
                'schema_sql' => $schemaSql,
                'rows' => $rows,
                'count' => count($rows),
            ], 'LocalSQL JSON chunk fetched.');
        }

        $sql = $this->localRowsToSql($table, $rows, $format);
        $ddl = $schemaSql ? $this->adaptLocalDdl($schemaSql, $format) : null;

        return ApiResponse::success([
            'job_id' => $jobId,
            'table' => $table,
            'chunk_index' => $chunkIndex,
            'ddl' => $ddl,
            'sql' => $sql,
            'count' => count($rows),
        ], 'LocalSQL SQL chunk fetched.');
    }

    private function isValidJobId(string $jobId): bool
    {
        return (bool) preg_match('/^[A-Za-z0-9_-]{4,64}$/', $jobId);
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     */
    private function localRowsToSql(string $table, array $rows, string $format): string
    {
        if ($rows === []) {
            return '';
        }

        $pdo = DB::getPdo();
        $colNames = array_keys($rows[0]);
        $quotedCols = implode(', ', array_map(fn (string $c): string => "`{$c}`", $colNames));

        $valueGroups = [];
        foreach ($rows as $row) {
            $vals = [];
            foreach ($colNames as $col) {
                $val = $row[$col] ?? null;
                if ($val === null) {
                    $vals[] = 'NULL';
                } elseif (is_bool($val)) {
                    $vals[] = $val ? '1' : '0';
                } elseif (is_int($val) || is_float($val)) {
                    $vals[] = (string) $val;
                } elseif (is_array($val) || is_object($val)) {
                    $vals[] = $pdo->quote((string) json_encode($val, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
                } else {
                    $vals[] = $pdo->quote((string) $val);
                }
            }
            $valueGroups[] = '('.implode(', ', $vals).')';
        }

        if ($format === 'sql_sqlite') {
            return "INSERT OR REPLACE INTO `{$table}` ({$quotedCols}) VALUES\n".implode(",\n", $valueGroups).";\n";
        }

        $updateCols = array_values(array_filter($colNames, fn (string $c): bool => $c !== 'remoteId' && $c !== 'id'));
        $sql = "INSERT INTO `{$table}` ({$quotedCols}) VALUES\n".implode(",\n", $valueGroups);
        if ($updateCols !== []) {
            $assignments = implode(', ', array_map(fn (string $c): string => "`{$c}` = VALUES(`{$c}`)", $updateCols));
            $sql .= "\nON DUPLICATE KEY UPDATE {$assignments}";
        }

        return $sql.";\n";
    }

    private function adaptLocalDdl(string $schemaSql, string $format): string
    {
        $ddl = preg_replace('/^CREATE TABLE\s+(?!IF NOT EXISTS\s+)/i', 'CREATE TABLE IF NOT EXISTS ', trim($schemaSql), 1);
        $ddl = rtrim((string) $ddl, ';').';';
        if ($format === 'sql_mysql') {
            $ddl = str_ireplace(['INTEGER PRIMARY KEY AUTOINCREMENT', 'AUTOINCREMENT'], ['BIGINT PRIMARY KEY AUTO_INCREMENT', 'AUTO_INCREMENT'], $ddl);
            $ddl = preg_replace('/\bTEXT\b/i', 'LONGTEXT', $ddl) ?? $ddl;
        }

        return $ddl;
    }
}
