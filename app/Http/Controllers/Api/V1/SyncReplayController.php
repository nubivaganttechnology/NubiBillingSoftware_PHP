<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\SyncDeadLetterQueue;
use App\Services\Security\DiagnosticPrivacyService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class SyncReplayController extends Controller
{
    protected SyncController $syncController;

    public function __construct(SyncController $syncController)
    {
        $this->syncController = $syncController;
    }

    /**
     * Replay a diagnostic outbox bundle safely into MySQL.
     * Failed or invalid mutations are moved to Dead-Letter Queue (DLQ).
     */
    public function replayBundle(Request $request): JsonResponse
    {
        $user = $request->user();
        $tenantId = $request->input('tenant_id') ?? $user->tenant_id ?? 'TENANT-DEFAULT';
        $businessId = $request->input('business_id') ?? $user->business_id;
        if ($businessId !== null && $businessId !== '' && ! $user->canAccessBusiness((string) $businessId)) {
            return response()->json([
                'status' => 'error',
                'message' => 'Forbidden business scope for sync replay.',
            ], 403);
        }

        $outboxRows = $request->input('outbox_rows', []);
        $writes = $request->input('writes', []);

        if (empty($outboxRows) && empty($writes)) {
            return response()->json([
                'status' => 'error',
                'message' => 'No outbox_rows or writes provided for replay.',
            ], 422);
        }

        $receiptId = 'REPLAY-'.strtoupper(Str::random(12));
        $succeeded = 0;
        $failedToDlq = 0;
        $results = [];

        // Normalize outboxRows to writes if provided
        $normalizedWrites = [];
        if (! empty($outboxRows)) {
            foreach ($outboxRows as $row) {
                $collection = $row['entityType'] ?? $row['collection'] ?? null;
                $docId = $row['documentId'] ?? $row['id'] ?? null;
                $operation = strtoupper((string) ($row['operation'] ?? 'UPDATE'));
                $batchId = $row['batchId'] ?? null;

                $rawPayload = $row['payloadJson'] ?? $row['payload'] ?? [];
                $fields = is_string($rawPayload) ? (json_decode($rawPayload, true) ?: []) : $rawPayload;

                if (! $collection || ! $docId) {
                    continue;
                }

                if ($operation === 'DELETE') {
                    $normalizedWrites[] = [
                        'delete' => "$collection/$docId",
                        '_meta' => ['batchId' => $batchId, 'collection' => $collection, 'docId' => $docId, 'payload' => $fields],
                    ];
                } else {
                    $normalizedWrites[] = [
                        'update' => [
                            'name' => "$collection/$docId",
                            'fields' => $fields,
                        ],
                        '_meta' => ['batchId' => $batchId, 'collection' => $collection, 'docId' => $docId, 'payload' => $fields],
                    ];
                }
            }
        } else {
            foreach ($writes as $w) {
                $normalizedWrites[] = $w;
            }
        }

        // Process writes with DLQ containment
        foreach ($normalizedWrites as $write) {
            $meta = $write['_meta'] ?? [];
            unset($write['_meta']);

            DB::beginTransaction();
            try {
                $subRequest = Request::create('/api/v1/sync/commit', 'POST', [
                    'writes' => [$write],
                ]);
                $subRequest->setUserResolver(fn () => $user);
                $response = $this->syncController->commit($subRequest);

                if ($response->getStatusCode() === 200) {
                    DB::commit();
                    $succeeded++;
                    $results[] = [
                        'target' => $meta['docId'] ?? 'unknown',
                        'status' => 'COMMITTED',
                    ];
                } else {
                    throw new \Exception('Sync commit returned status '.$response->getStatusCode());
                }
            } catch (\Throwable $e) {
                DB::rollBack();
                $failedToDlq++;

                $collection = $meta['collection'] ?? 'unknown';
                $docId = $meta['docId'] ?? (string) Str::uuid();
                $batchId = $meta['batchId'] ?? null;

                SyncDeadLetterQueue::create([
                    'tenant_id' => $tenantId,
                    'business_id' => $businessId,
                    'collection' => $collection,
                    'document_id' => $docId,
                    'batch_id' => $batchId,
                    'error_code' => 'REPLAY_VALIDATION_ERROR',
                    'error_message' => DiagnosticPrivacyService::sanitizeText($e->getMessage(), 500),
                    'payload' => DiagnosticPrivacyService::redactValue($meta['payload'] ?? $write, null, (string) $collection),
                    'status' => 'FAILED',
                ]);

                $results[] = [
                    'target' => $docId,
                    'status' => 'QUEUED_IN_DLQ',
                    'error' => DiagnosticPrivacyService::sanitizeText($e->getMessage(), 300),
                ];
            }
        }

        return response()->json([
            'status' => 'success',
            'data' => [
                'receipt_id' => $receiptId,
                'total' => count($normalizedWrites),
                'succeeded' => $succeeded,
                'queued_to_dlq' => $failedToDlq,
                'processed_at' => Carbon::now()->toIso8601String(),
                'results' => $results,
            ],
        ]);
    }

    /**
     * List items stored in Dead-Letter Queue.
     */
    public function listDlq(Request $request): JsonResponse
    {
        $status = $request->query('status', 'FAILED');
        $query = SyncDeadLetterQueue::query();

        if ($status !== 'ALL') {
            $query->where('status', $status);
        }

        $items = $query->orderBy('id', 'desc')->paginate(25);

        return response()->json([
            'status' => 'success',
            'data' => $items,
        ]);
    }

    /**
     * Reprocess a single DLQ item after inspection or manual modification.
     */
    public function reprocessDlq(Request $request, int $id): JsonResponse
    {
        $dlq = SyncDeadLetterQueue::findOrFail($id);
        $user = $request->user();

        $payload = $request->input('payload', $dlq->payload);
        $collection = $dlq->collection;
        $docId = $dlq->document_id;

        DB::beginTransaction();
        try {
            $write = [
                'update' => [
                    'name' => "$collection/$docId",
                    'fields' => $payload,
                ],
            ];

            $subRequest = Request::create('/api/v1/sync/commit', 'POST', [
                'writes' => [$write],
            ]);
            $subRequest->setUserResolver(fn () => $user);
            $response = $this->syncController->commit($subRequest);

            if ($response->getStatusCode() === 200) {
                $dlq->status = 'REPROCESSED';
                $dlq->resolved_by = $user ? $user->id : null;
                $dlq->resolved_at = Carbon::now();
                $dlq->save();

                DB::commit();

                return response()->json([
                    'status' => 'success',
                    'message' => 'DLQ item reprocessed successfully into MySQL.',
                ]);
            } else {
                throw new \Exception('Re-commit failed with status '.$response->getStatusCode());
            }
        } catch (\Throwable $e) {
            DB::rollBack();

            return response()->json([
                'status' => 'error',
                'message' => 'Failed to reprocess DLQ item: '.$e->getMessage(),
            ], 422);
        }
    }

    /**
     * Discard an invalid DLQ item.
     */
    public function discardDlq(Request $request, int $id): JsonResponse
    {
        $dlq = SyncDeadLetterQueue::findOrFail($id);
        $user = $request->user();

        $dlq->status = 'DISCARDED';
        $dlq->resolved_by = $user ? $user->id : null;
        $dlq->resolved_at = Carbon::now();
        $dlq->save();

        return response()->json([
            'status' => 'success',
            'message' => 'DLQ item discarded.',
        ]);
    }

    /**
     * Send a remote command (e.g. FORCE_RESYNC, RESOLVE_CONFLICTS, UPLOAD_SYNC_DIAGNOSTIC) to a client session.
     */
    public function sendCommand(Request $request, string $sessionId): JsonResponse
    {
        if (! DiagnosticPrivacyService::isValidSessionId($sessionId)) {
            return response()->json([
                'status' => 'error',
                'message' => 'Invalid session identifier.',
            ], 422);
        }

        $validated = $request->validate([
            'command' => 'required|string|in:FORCE_RESYNC,RESOLVE_CONFLICTS,UPLOAD_SYNC_DIAGNOSTIC,CLEAR_RESOLVED_CONFLICTS',
        ]);

        $command = $validated['command'];
        Cache::put("remote_cmd:$sessionId", $command, now()->addMinutes(15));

        return response()->json([
            'status' => 'success',
            'message' => "Remote command '$command' dispatched to client session.",
            'session_id' => $sessionId,
            'command' => $command,
        ]);
    }

    /**
     * Download the redacted diagnostic package for a session.
     */
    public function downloadDiagnostic(string $sessionId)
    {
        if (! DiagnosticPrivacyService::isValidSessionId($sessionId)) {
            return response()->json([
                'status' => 'error',
                'message' => 'Invalid session identifier.',
            ], 422);
        }

        $path = "sync_diagnostics/{$sessionId}.json";
        if (! Storage::disk('local')->exists($path)) {
            return response()->json([
                'status' => 'error',
                'message' => 'Diagnostic package not found for this session.',
            ], 404);
        }

        $decoded = json_decode((string) Storage::disk('local')->get($path), true);
        $redacted = DiagnosticPrivacyService::redactValue(is_array($decoded) ? $decoded : []);
        $encoded = (string) json_encode($redacted, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return response($encoded, 200, [
            'Content-Type' => 'application/json',
            'Content-Disposition' => "attachment; filename=\"sync_diagnostic_{$sessionId}.json\"",
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    /**
     * Request a remote client session to upload its sync diagnostic package.
     */
    public function requestRemoteDiagnostic(string $sessionId): JsonResponse
    {
        if (! DiagnosticPrivacyService::isValidSessionId($sessionId)) {
            return response()->json([
                'status' => 'error',
                'message' => 'Invalid session identifier.',
            ], 422);
        }

        Cache::put("remote_cmd:$sessionId", 'UPLOAD_SYNC_DIAGNOSTIC', now()->addMinutes(15));

        return response()->json([
            'status' => 'success',
            'message' => 'Remote sync diagnostic requested. Client will upload on next heartbeat.',
            'session_id' => $sessionId,
        ]);
    }

    /**
     * Fetch the redacted diagnostic package and redacted MySQL records for comparison.
     */
    public function getRemoteDiagnostic(string $sessionId): JsonResponse
    {
        if (! DiagnosticPrivacyService::isValidSessionId($sessionId)) {
            return response()->json([
                'status' => 'error',
                'message' => 'Invalid session identifier.',
            ], 422);
        }

        $path = "sync_diagnostics/{$sessionId}.json";
        if (! Storage::disk('local')->exists($path)) {
            return response()->json([
                'status' => 'pending',
                'message' => 'Diagnostic package not yet uploaded or pending next heartbeat.',
                'session_id' => $sessionId,
            ], 202);
        }

        $raw = Storage::disk('local')->get($path);
        $diagnosticRaw = json_decode($raw, true) ?: [];
        $tenantId = $diagnosticRaw['tenant_id'] ?? null;
        $diagnostic = DiagnosticPrivacyService::redactValue($diagnosticRaw);

        // Fetch corresponding MySQL records for structural comparison with PII/financial fields redacted
        $mysqlRecords = [];
        if ($tenantId) {
            $collections = ['invoices', 'products', 'customers', 'stock_balances'];
            foreach ($collections as $col) {
                if (Schema::hasTable($col)) {
                    $rows = DB::table($col)
                        ->where('tenant_id', $tenantId)
                        ->orderBy('updated_at', 'desc')
                        ->limit(20)
                        ->get()
                        ->map(fn ($r) => (array) $r)
                        ->all();
                    $mysqlRecords[$col] = DiagnosticPrivacyService::redactRows($rows, $col);
                }
            }
        }

        return response()->json([
            'status' => 'success',
            'data' => [
                'diagnostic' => $diagnostic,
                'mysql_comparison' => $mysqlRecords,
            ],
        ]);
    }
}
