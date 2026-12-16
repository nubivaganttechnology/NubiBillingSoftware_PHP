<?php

namespace App\Services\Subscription;

use App\Exceptions\SubscriptionException;
use App\Models\AuditLog;
use App\Models\LicenseSigningKey;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use JsonException;
use Throwable;

/**
 * Manages Ed25519 signing key registration, rotation, public-key retention,
 * server-side private-key loading, and detached signing/verification.
 *
 * Private signing keys are NEVER persisted to any database table or logged.
 */
class Ed25519KeyManager
{
    private const KEY_REGISTRY_LOCK_NAME = 'nubibill:subscription:license_signing_keys';

    private const KEY_REGISTRY_LOCK_TIMEOUT_SECONDS = 5;

    public function assertCryptoAvailable(): void
    {
        if (! extension_loaded('sodium')
            || ! function_exists('sodium_crypto_sign_detached')
            || ! function_exists('sodium_crypto_sign_verify_detached')
            || ! function_exists('sodium_crypto_sign_publickey_from_secretkey')) {
            throw new SubscriptionException(
                'Libsodium Ed25519 cryptographic extension is required.',
                'CRYPTO_DEPENDENCY_MISSING',
                500
            );
        }
    }

    /**
     * Register a public key in license_signing_keys (without storing any private key).
     * When $activate is true, atomically retires any previously ACTIVE key and records audit history.
     */
    public function registerPublicKey(
        string $keyId,
        string $publicKeyBase64,
        bool $activate = true,
        ?CarbonImmutable $atUtc = null,
        string $actorId = 'SYSTEM',
        ?string $reason = null,
    ): LicenseSigningKey {
        $this->assertCryptoAvailable();

        $normalizedKeyId = trim($keyId);
        if ($normalizedKeyId === '') {
            throw new SubscriptionException('Signing key ID must not be empty.', 'INVALID_KEY_ID', 422);
        }

        $normalizedActorId = trim($actorId);
        if ($normalizedActorId === '') {
            throw new SubscriptionException('Signing key lifecycle action requires an actor ID.', 'INVALID_ACTOR', 422);
        }

        $publicBytes = $this->decodePublicKeyBytes($publicKeyBase64);
        $publicSha256 = hash('sha256', $publicBytes);
        $nowUtc = ($atUtc ?? CarbonImmutable::now('UTC'))->utc();

        return $this->withKeyRegistryLock(function () use (
            $normalizedKeyId,
            $publicKeyBase64,
            $publicSha256,
            $activate,
            $nowUtc,
            $normalizedActorId,
            $reason,
        ): LicenseSigningKey {
            $retiredPrevious = [];
            if ($activate) {
                $priorActives = LicenseSigningKey::query()
                    ->where('status', LicenseSigningKey::STATUS_ACTIVE)
                    ->where('key_id', '!=', $normalizedKeyId)
                    ->lockForUpdate()
                    ->get();

                foreach ($priorActives as $prior) {
                    $retiredPrevious[] = [
                        'key_id' => (string) $prior->key_id,
                        'status' => (string) $prior->status,
                    ];
                    $prior->status = LicenseSigningKey::STATUS_RETIRED;
                    $prior->syncActiveSlot();
                    $prior->retired_at = $nowUtc;
                    $prior->save();
                }
            }

            $existing = LicenseSigningKey::query()
                ->where('key_id', $normalizedKeyId)
                ->lockForUpdate()
                ->first();

            if ($existing) {
                if (! hash_equals((string) $existing->public_key_base64, $publicKeyBase64)) {
                    throw new SubscriptionException(
                        'Key ID is already registered with a different public key.',
                        'KEY_ID_CONFLICT',
                        409
                    );
                }

                $prevState = [
                    'key_id' => (string) $existing->key_id,
                    'status' => (string) $existing->status,
                    'retired_at' => $existing->retired_at?->toIso8601String(),
                ];

                if ($activate && strtoupper((string) $existing->status) !== LicenseSigningKey::STATUS_ACTIVE) {
                    if (strtoupper((string) $existing->status) === LicenseSigningKey::STATUS_REVOKED) {
                        throw new SubscriptionException(
                            'Revoked signing key cannot be re-activated.',
                            'SIGNING_KEY_REVOKED',
                            409
                        );
                    }
                    $existing->status = LicenseSigningKey::STATUS_ACTIVE;
                    $existing->syncActiveSlot();
                    $existing->retired_at = null;
                    $existing->save();

                    $this->recordKeyAudit(
                        action: $retiredPrevious !== [] ? 'KEY_ROTATED' : 'KEY_ACTIVATED',
                        keyId: $normalizedKeyId,
                        actorId: $normalizedActorId,
                        reason: $reason ?? 'Signing key activated',
                        previousValues: [
                            'target_key' => $prevState,
                            'retired_keys' => $retiredPrevious,
                        ],
                        updatedValues: [
                            'key_id' => $normalizedKeyId,
                            'algorithm' => LicenseSigningKey::ALGORITHM_ED25519,
                            'public_key_sha256' => $publicSha256,
                            'status' => (string) $existing->status,
                            'activated_at' => $existing->activated_at?->toIso8601String(),
                            'retired_at' => null,
                            'occurred_at_utc' => $nowUtc->toIso8601String(),
                        ],
                        nowUtc: $nowUtc,
                    );
                }

                return $existing->fresh();
            }

            $key = new LicenseSigningKey([
                'key_id' => $normalizedKeyId,
                'algorithm' => LicenseSigningKey::ALGORITHM_ED25519,
                'public_key_base64' => $publicKeyBase64,
                'status' => $activate ? LicenseSigningKey::STATUS_ACTIVE : LicenseSigningKey::STATUS_RETIRED,
                'activated_at' => $nowUtc,
                'retired_at' => $activate ? null : $nowUtc,
                'created_at' => $nowUtc,
            ]);
            $key->syncActiveSlot();
            $key->save();

            $this->recordKeyAudit(
                action: ($activate && $retiredPrevious !== []) ? 'KEY_ROTATED' : 'KEY_REGISTERED',
                keyId: $normalizedKeyId,
                actorId: $normalizedActorId,
                reason: $reason ?? (($activate && $retiredPrevious !== []) ? 'Active Ed25519 signing key rotated' : 'Ed25519 public key registered'),
                previousValues: $retiredPrevious !== [] ? ['retired_keys' => $retiredPrevious] : null,
                updatedValues: [
                    'key_id' => $normalizedKeyId,
                    'algorithm' => LicenseSigningKey::ALGORITHM_ED25519,
                    'public_key_sha256' => $publicSha256,
                    'status' => (string) $key->status,
                    'activated_at' => $nowUtc->toIso8601String(),
                    'retired_at' => $activate ? null : $nowUtc->toIso8601String(),
                    'occurred_at_utc' => $nowUtc->toIso8601String(),
                ],
                nowUtc: $nowUtc,
            );

            return $key->fresh();
        });
    }

    /**
     * Rotate to a new active signing key while retaining retired historical public keys
     * so previously issued licenses remain verifiable.
     */
    public function rotateActiveKey(
        string $newKeyId,
        string $newPublicKeyBase64,
        ?CarbonImmutable $atUtc = null,
        string $actorId = 'SYSTEM',
        ?string $reason = null,
    ): LicenseSigningKey {
        return $this->registerPublicKey(
            keyId: $newKeyId,
            publicKeyBase64: $newPublicKeyBase64,
            activate: true,
            atUtc: $atUtc,
            actorId: $actorId,
            reason: $reason ?? 'Active Ed25519 signing key rotated',
        );
    }

    /**
     * Explicitly revoke a signing key. Under INVALIDATE policy, tokens signed by
     * a revoked key fail server-side verification.
     */
    public function revokeKey(
        string $keyId,
        ?CarbonImmutable $atUtc = null,
        string $actorId = 'SYSTEM',
        string $reason = 'Signing key revoked',
    ): LicenseSigningKey {
        $normalizedActorId = trim($actorId);
        if ($normalizedActorId === '') {
            throw new SubscriptionException('Signing key revocation requires an actor ID.', 'INVALID_ACTOR', 422);
        }
        if (trim($reason) === '') {
            throw new SubscriptionException('Signing key revocation requires a non-empty reason.', 'REASON_REQUIRED', 422);
        }

        $nowUtc = ($atUtc ?? CarbonImmutable::now('UTC'))->utc();

        return $this->withKeyRegistryLock(function () use ($keyId, $nowUtc, $normalizedActorId, $reason): LicenseSigningKey {
            $key = LicenseSigningKey::query()->where('key_id', $keyId)->lockForUpdate()->first();
            if (! $key) {
                throw new SubscriptionException("Signing key '{$keyId}' not found.", 'SIGNING_KEY_NOT_FOUND', 404);
            }

            if (strtoupper((string) $key->status) !== LicenseSigningKey::STATUS_REVOKED) {
                $prevState = [
                    'key_id' => (string) $key->key_id,
                    'status' => (string) $key->status,
                    'retired_at' => $key->retired_at?->toIso8601String(),
                ];

                $key->status = LicenseSigningKey::STATUS_REVOKED;
                $key->syncActiveSlot();
                $key->retired_at = $key->retired_at ?? $nowUtc;
                $key->revoked_at = $nowUtc;
                $key->revocation_reason = $reason;
                $key->save();

                $this->recordKeyAudit(
                    action: 'KEY_REVOKED',
                    keyId: (string) $key->key_id,
                    actorId: $normalizedActorId,
                    reason: $reason,
                    previousValues: $prevState,
                    updatedValues: [
                        'key_id' => (string) $key->key_id,
                        'status' => LicenseSigningKey::STATUS_REVOKED,
                        'retired_at' => $key->retired_at?->toIso8601String(),
                        'occurred_at_utc' => $nowUtc->toIso8601String(),
                    ],
                    nowUtc: $nowUtc,
                );
            }

            return $key->fresh();
        });
    }

    /**
     * Load and validate the active signing key and matching server-side private key.
     *
     * @return array{key: LicenseSigningKey, secret_key_bytes: string}
     */
    public function resolveActiveSigningMaterial(): array
    {
        $this->assertCryptoAvailable();

        return $this->withKeyRegistryLock(function (): array {
            $activeKeys = LicenseSigningKey::query()->active()->lockForUpdate()->get();
            if ($activeKeys->count() !== 1) {
                throw new SubscriptionException(
                    'Exactly one active Ed25519 signing key must be registered.',
                    'ACTIVE_SIGNING_KEY_INVALID',
                    500
                );
            }

            /** @var LicenseSigningKey $activeKey */
            $activeKey = $activeKeys->first();
            $privateKeyB64 = $this->lookupConfiguredPrivateKey((string) $activeKey->key_id);
            if ($privateKeyB64 === null || trim($privateKeyB64) === '') {
                throw new SubscriptionException(
                    'Active Ed25519 private signing key is missing from server configuration.',
                    'SIGNING_PRIVATE_KEY_MISSING',
                    500
                );
            }

            $secretBytes = $this->decodeSecretKeyBytes($privateKeyB64);
            $registeredPublicBytes = $this->decodePublicKeyBytes((string) $activeKey->public_key_base64);
            $derivedPublicBytes = sodium_crypto_sign_publickey_from_secretkey($secretBytes);

            if (! hash_equals($registeredPublicBytes, $derivedPublicBytes)) {
                sodium_memzero($secretBytes);
                throw new SubscriptionException(
                    'Configured Ed25519 private key does not match the registered active public key.',
                    'SIGNING_KEY_MISMATCH',
                    500
                );
            }

            return [
                'key' => $activeKey,
                'secret_key_bytes' => $secretBytes,
            ];
        });
    }

    /**
     * Sign canonical UTF-8 payload bytes using Ed25519 detached signature and zeroize key memory.
     */
    public function signCanonicalBytes(string $canonicalBytes, string $secretKeyBytes): string
    {
        $this->assertCryptoAvailable();

        try {
            $rawSig = sodium_crypto_sign_detached($canonicalBytes, $secretKeyBytes);

            return base64_encode($rawSig);
        } finally {
            sodium_memzero($secretKeyBytes);
        }
    }

    /**
     * Verify a detached Ed25519 signature against canonical bytes and a base64 public key.
     */
    public function verifySignature(string $canonicalBytes, string $signatureBase64, string $publicKeyBase64): bool
    {
        $this->assertCryptoAvailable();

        $signatureBytes = base64_decode($signatureBase64, true);
        if (! is_string($signatureBytes) || strlen($signatureBytes) !== SODIUM_CRYPTO_SIGN_BYTES) {
            return false;
        }

        try {
            $publicBytes = $this->decodePublicKeyBytes($publicKeyBase64);
        } catch (SubscriptionException) {
            return false;
        }

        return sodium_crypto_sign_verify_detached($signatureBytes, $canonicalBytes, $publicBytes);
    }

    /**
     * Serialize signing-key operations across PHP workers before opening/wrapping DB transactions.
     *
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    private function withKeyRegistryLock(callable $callback): mixed
    {
        $connection = DB::connection();
        $driver = $connection->getDriverName();

        if (in_array($driver, ['mysql', 'mariadb'], true)) {
            $lockRow = $connection->selectOne(
                'SELECT GET_LOCK(?, ?) AS acquired',
                [self::KEY_REGISTRY_LOCK_NAME, self::KEY_REGISTRY_LOCK_TIMEOUT_SECONDS]
            );

            if ((int) ($lockRow->acquired ?? 0) !== 1) {
                throw new SubscriptionException(
                    'Unable to acquire signing key registry lock.',
                    'KEY_REGISTRY_LOCK_TIMEOUT',
                    503
                );
            }

            try {
                return DB::transaction($callback, 3);
            } finally {
                try {
                    $connection->selectOne('SELECT RELEASE_LOCK(?) AS released', [self::KEY_REGISTRY_LOCK_NAME]);
                } catch (Throwable) {
                    // Do not mask primary exception on release; connection close also releases MySQL session locks.
                }
            }
        }

        try {
            return Cache::lock(self::KEY_REGISTRY_LOCK_NAME, 10)->block(
                self::KEY_REGISTRY_LOCK_TIMEOUT_SECONDS,
                fn (): mixed => DB::transaction($callback, 3)
            );
        } catch (LockTimeoutException) {
            throw new SubscriptionException(
                'Unable to acquire signing key registry lock.',
                'KEY_REGISTRY_LOCK_TIMEOUT',
                503
            );
        }
    }

    /**
     * Append a global key lifecycle record to audit_logs inside the active transaction.
     *
     * @param  array<string, mixed>|null  $previousValues
     * @param  array<string, mixed>  $updatedValues
     */
    private function recordKeyAudit(
        string $action,
        string $keyId,
        string $actorId,
        string $reason,
        ?array $previousValues,
        array $updatedValues,
        CarbonImmutable $nowUtc,
    ): void {
        $logId = 'AUDIT-'.strtoupper(Str::random(16));
        $utcString = $nowUtc->format('Y-m-d H:i:s');

        $payload = [
            'fields' => [
                'id' => $logId,
                'superAdminId' => $actorId,
                'module' => 'license_signing_keys',
                'recordId' => $keyId,
                'action' => strtoupper($action),
                'reason' => $reason,
                'previousValues' => $previousValues,
                'updatedValues' => $updatedValues,
                'timestampUtc' => $nowUtc->toIso8601String(),
            ],
            '_documentId' => $logId,
            '_documentPath' => "audit_logs/{$logId}",
        ];

        $log = new AuditLog([
            'id' => $logId,
            'super_admin_id' => $actorId,
            'module' => 'license_signing_keys',
            'record_id' => $keyId,
            'action' => strtoupper($action),
            'previous_values' => $previousValues,
            'updated_values' => $updatedValues,
            'status' => 'ACTIVE',
            'is_deleted' => false,
            'payload' => $payload,
            'document_path' => "audit_logs/{$logId}",
        ]);
        $log->timestamps = false;
        $log->forceFill([
            'created_at' => $utcString,
            'updated_at' => $utcString,
        ]);
        $log->save();
    }

    private function lookupConfiguredPrivateKey(string $keyId): ?string
    {
        $configuredKeys = $this->parseConfiguredPrivateKeyMap(config('subscription.signing.private_keys'));
        if ($configuredKeys !== null) {
            if (array_key_exists($keyId, $configuredKeys)) {
                return $configuredKeys[$keyId];
            }
        }

        $configuredActiveId = config('subscription.signing.active_key_id');
        $configuredPrivate = config('subscription.signing.active_private_key');

        if ($configuredActiveId !== null && ! is_string($configuredActiveId)) {
            throw new SubscriptionException('Configured active key ID is invalid.', 'INVALID_PRIVATE_KEY_CONFIG', 500);
        }
        if ($configuredPrivate !== null && ! is_string($configuredPrivate)) {
            throw new SubscriptionException('Configured active private key is invalid.', 'INVALID_PRIVATE_KEY_CONFIG', 500);
        }

        if (is_string($configuredActiveId)
            && trim($configuredActiveId) === $keyId
            && is_string($configuredPrivate)
            && trim($configuredPrivate) !== '') {
            return $configuredPrivate;
        }

        return null;
    }

    /**
     * Strictly parse and validate SUBSCRIPTION_ED25519_PRIVATE_KEYS configuration.
     *
     * @return array<string, string>|null
     */
    private function parseConfiguredPrivateKeyMap(mixed $rawMap): ?array
    {
        if ($rawMap === null || (is_string($rawMap) && trim($rawMap) === '')) {
            return null;
        }

        if (is_string($rawMap)) {
            try {
                $decoded = json_decode($rawMap, true, 8, JSON_THROW_ON_ERROR);
            } catch (JsonException) {
                throw new SubscriptionException(
                    'Configured Ed25519 private_keys JSON is malformed.',
                    'INVALID_PRIVATE_KEY_CONFIG',
                    500
                );
            }
        } elseif (is_array($rawMap)) {
            $decoded = $rawMap;
        } else {
            throw new SubscriptionException(
                'Configured Ed25519 private_keys structure is invalid.',
                'INVALID_PRIVATE_KEY_CONFIG',
                500
            );
        }

        if (! is_array($decoded) || ($decoded !== [] && array_is_list($decoded))) {
            throw new SubscriptionException(
                'Configured Ed25519 private_keys must be a key-to-secret object.',
                'INVALID_PRIVATE_KEY_CONFIG',
                500
            );
        }

        $normalized = [];
        foreach ($decoded as $rawKeyId => $rawSecret) {
            if (! is_string($rawKeyId) || trim($rawKeyId) === '' || ! is_string($rawSecret) || trim($rawSecret) === '') {
                throw new SubscriptionException(
                    'Configured Ed25519 private_keys contains an empty or non-string entry.',
                    'INVALID_PRIVATE_KEY_CONFIG',
                    500
                );
            }

            $trimmedKeyId = trim($rawKeyId);
            if ($trimmedKeyId !== $rawKeyId || array_key_exists($trimmedKeyId, $normalized)) {
                throw new SubscriptionException(
                    'Configured Ed25519 private_keys contains ambiguous or duplicate key IDs.',
                    'AMBIGUOUS_PRIVATE_KEY_CONFIG',
                    500
                );
            }

            $secretBytes = $this->decodeSecretKeyBytes($rawSecret);
            sodium_memzero($secretBytes);
            $normalized[$trimmedKeyId] = $rawSecret;
        }

        return $normalized;
    }

    private function decodePublicKeyBytes(string $publicKeyBase64): string
    {
        $bytes = base64_decode($publicKeyBase64, true);
        if (! is_string($bytes) || strlen($bytes) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) {
            throw new SubscriptionException(
                'Invalid Ed25519 public key format or length.',
                'INVALID_PUBLIC_KEY',
                422
            );
        }

        return $bytes;
    }

    private function decodeSecretKeyBytes(string $privateKeyBase64): string
    {
        $bytes = base64_decode($privateKeyBase64, true);
        if (! is_string($bytes) || strlen($bytes) !== SODIUM_CRYPTO_SIGN_SECRETKEYBYTES) {
            throw new SubscriptionException(
                'Invalid Ed25519 private key format or length.',
                'INVALID_PRIVATE_KEY',
                500
            );
        }

        return $bytes;
    }
}
