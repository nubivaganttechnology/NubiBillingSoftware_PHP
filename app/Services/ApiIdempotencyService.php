<?php

namespace App\Services;

use App\Http\Responses\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ApiIdempotencyService
{
    /**
     * Extract and validate an optional idempotency key from header or request body.
     *
     * @throws ValidationException
     */
    public function resolveKey(Request $request): ?string
    {
        $headerKey = $request->header('Idempotency-Key');
        $bodyKey = $request->input('idempotency_key');
        $raw = $headerKey !== null && trim((string) $headerKey) !== ''
            ? trim((string) $headerKey)
            : ($bodyKey !== null ? trim((string) $bodyKey) : '');

        if ($raw === '') {
            return null;
        }

        if (strlen($raw) > 120) {
            throw ValidationException::withMessages([
                'idempotency_key' => ['The idempotency key may not be greater than 120 characters.'],
            ]);
        }

        if (preg_match('/\s/', $raw)) {
            throw ValidationException::withMessages([
                'idempotency_key' => ['The idempotency key must not contain whitespace.'],
            ]);
        }

        return $raw;
    }

    /**
     * Compute a deterministic SHA-256 hash over canonical request data.
     *
     * @param  array<string, mixed>  $canonicalPayload
     */
    public function hashPayload(array $canonicalPayload): string
    {
        $normalized = $this->sortRecursive($canonicalPayload);

        return hash('sha256', (string) json_encode($normalized, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    /**
     * Execute a resource creation callback atomically with idempotency tracking.
     *
     * @param  array<string, mixed>  $canonicalPayload
     * @param  callable(): array{resource_id: string, data: array<string, mixed>, message: string}  $callback
     */
    public function execute(
        string $userId,
        string $businessId,
        string $operation,
        ?string $idempotencyKey,
        array $canonicalPayload,
        callable $callback
    ): JsonResponse {
        if ($idempotencyKey === null) {
            try {
                $created = DB::transaction(fn () => $callback());
            } catch (IdempotencyAbortResponseException $e) {
                return $e->response;
            }

            $data = $created['data'];
            $data['idempotent_replay'] = false;

            return ApiResponse::success($data, $created['message'], 201);
        }

        $requestHash = $this->hashPayload($canonicalPayload);

        $preExisting = DB::table('api_idempotency_keys')
            ->where('user_id', $userId)
            ->where('business_id', $businessId)
            ->where('operation', $operation)
            ->where('idempotency_key', $idempotencyKey)
            ->first();

        if ($preExisting) {
            $replay = $this->buildExistingResponse($preExisting, $requestHash);
            if ($replay !== null) {
                return $replay;
            }
        }

        try {
            return DB::transaction(function () use (
                $userId,
                $businessId,
                $operation,
                $idempotencyKey,
                $requestHash,
                $callback
            ): JsonResponse {
                $now = now();
                $inserted = DB::table('api_idempotency_keys')->insertOrIgnore([
                    'user_id' => $userId,
                    'business_id' => $businessId,
                    'operation' => $operation,
                    'idempotency_key' => $idempotencyKey,
                    'request_hash' => $requestHash,
                    'resource_id' => null,
                    'status' => 'PROCESSING',
                    'response_status' => 201,
                    'response_payload' => null,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);

                if ($inserted === 0) {
                    $existing = DB::table('api_idempotency_keys')
                        ->where('user_id', $userId)
                        ->where('business_id', $businessId)
                        ->where('operation', $operation)
                        ->where('idempotency_key', $idempotencyKey)
                        ->lockForUpdate()
                        ->first();

                    if ($existing) {
                        $replay = $this->buildExistingResponse($existing, $requestHash);
                        if ($replay !== null) {
                            return $replay;
                        }

                        return ApiResponse::error(
                            'A request with this idempotency key is currently in progress. Please retry shortly.',
                            409,
                            null,
                            'IDEMPOTENCY_IN_PROGRESS'
                        );
                    }
                }

                $created = $callback();
                $storedPayload = [
                    'data' => $created['data'],
                    'message' => $created['message'],
                ];

                DB::table('api_idempotency_keys')
                    ->where('user_id', $userId)
                    ->where('business_id', $businessId)
                    ->where('operation', $operation)
                    ->where('idempotency_key', $idempotencyKey)
                    ->update([
                        'resource_id' => $created['resource_id'],
                        'status' => 'COMPLETED',
                        'response_status' => 201,
                        'response_payload' => json_encode($storedPayload),
                        'updated_at' => now(),
                    ]);

                $data = $created['data'];
                $data['idempotent_replay'] = false;

                return ApiResponse::success($data, $created['message'], 201);
            });
        } catch (IdempotencyAbortResponseException $e) {
            return $e->response;
        }
    }

    /**
     * Build a mismatch or replay response for an existing idempotency row.
     */
    private function buildExistingResponse(object $existing, string $requestHash): ?JsonResponse
    {
        if (! hash_equals((string) $existing->request_hash, $requestHash)) {
            return ApiResponse::error(
                'This idempotency key has already been used with a different request payload.',
                409,
                null,
                'IDEMPOTENCY_KEY_REUSE_MISMATCH'
            );
        }

        if ($existing->status === 'COMPLETED' && $existing->response_payload !== null) {
            $decoded = json_decode((string) $existing->response_payload, true) ?: [];
            $data = is_array($decoded['data'] ?? null) ? $decoded['data'] : [];
            $data['idempotent_replay'] = true;
            $message = (string) ($decoded['message'] ?? 'Request already processed.');

            return ApiResponse::success($data, $message, 200);
        }

        return null;
    }

    /**
     * @param  array<mixed>  $value
     * @return array<mixed>
     */
    private function sortRecursive(array $value): array
    {
        if (array_is_list($value)) {
            return array_map(fn ($item) => is_array($item) ? $this->sortRecursive($item) : $item, $value);
        }

        ksort($value);
        foreach ($value as $k => $v) {
            if (is_array($v)) {
                $value[$k] = $this->sortRecursive($v);
            }
        }

        return $value;
    }
}

class IdempotencyAbortResponseException extends \RuntimeException
{
    public function __construct(public readonly JsonResponse $response)
    {
        parent::__construct('Idempotent transaction aborted with JSON response.');
    }
}
