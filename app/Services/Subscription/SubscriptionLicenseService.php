<?php

namespace App\Services\Subscription;

use App\Exceptions\SubscriptionException;
use App\Models\BusinessLicenseToken;
use App\Models\BusinessSubscription;
use App\Models\LicenseSigningKey;
use App\Models\Plan;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

/**
 * Issues, rotates, and revokes Ed25519-signed offline licenses derived from
 * authoritative Laravel subscription snapshots and resolved entitlements.
 */
class SubscriptionLicenseService
{
    public function __construct(
        private readonly SubscriptionLedgerService $ledger,
        private readonly SubscriptionEntitlementService $entitlements,
        private readonly Ed25519KeyManager $keyManager,
        private readonly LicensePayloadCanonicalizer $canonicalizer,
        private readonly SubscriptionLicenseVerifier $verifier,
    ) {}

    /**
     * Validate and return the configured D3 offline verification TTL in seconds.
     */
    public function getValidatedOfflineTtlSeconds(): int
    {
        $raw = config('subscription.offline_verification_ttl_seconds', 259200);
        $min = (int) config('subscription.offline_verification_ttl_min_seconds', 60);

        if (is_bool($raw) || is_array($raw) || is_float($raw)) {
            throw new SubscriptionException(
                'Configured offline verification TTL must be an integer number of seconds.',
                'INVALID_OFFLINE_TTL_CONFIG',
                500
            );
        }

        if (is_string($raw)) {
            if (! preg_match('/^\d+$/', trim($raw))) {
                throw new SubscriptionException(
                    'Configured offline verification TTL must be a positive integer.',
                    'INVALID_OFFLINE_TTL_CONFIG',
                    500
                );
            }
            $ttl = (int) trim($raw);
        } elseif (is_int($raw)) {
            $ttl = $raw;
        } else {
            throw new SubscriptionException(
                'Configured offline verification TTL is invalid.',
                'INVALID_OFFLINE_TTL_CONFIG',
                500
            );
        }

        if ($ttl < $min || $ttl > 259200) {
            throw new SubscriptionException(
                "Configured offline verification TTL ({$ttl}s) is outside the allowed range [{$min}s, 259200s].",
                'INVALID_OFFLINE_TTL_CONFIG',
                500
            );
        }

        return $ttl;
    }

    /**
     * Issue a signed Ed25519 license for a business's currently active subscription.
     * Supersedes any prior unrevoked license version for the business so only one
     * current valid license version exists at a time.
     */
    public function issueForBusiness(
        string $businessId,
        string $actorType,
        string $actorId,
        ?string $idempotencyKey = null,
        ?CarbonImmutable $atUtc = null,
    ): BusinessLicenseToken {
        if (trim($actorId) === '') {
            throw new SubscriptionException('License issuance requires an actor ID.', 'INVALID_ACTOR', 422);
        }

        $ttlSeconds = $this->getValidatedOfflineTtlSeconds();

        return $this->ledger->withBusinessLock($businessId, function ($business, CarbonImmutable $nowUtc) use (
            $businessId,
            $actorType,
            $actorId,
            $idempotencyKey,
            $ttlSeconds,
        ): BusinessLicenseToken {
            return $this->issueLockedForBusiness(
                businessId: $businessId,
                actorType: $actorType,
                actorId: $actorId,
                ttlSeconds: $ttlSeconds,
                nowUtc: $nowUtc,
                idempotencyKey: $idempotencyKey,
            );
        }, $atUtc);
    }

    /**
     * Atomically verify an optional client-presented offline license proof and return
     * the authoritative current active license inside the business transaction lock,
     * eliminating any TOCTOU window between verification and issuance/reuse.
     */
    public function verifyAndRefreshForBusiness(
        string $businessId,
        string $actorType,
        string $actorId,
        ?string $canonicalPayload = null,
        ?string $signatureBase64 = null,
        ?string $idempotencyKey = null,
        ?CarbonImmutable $atUtc = null,
    ): BusinessLicenseToken {
        if (trim($actorId) === '') {
            throw new SubscriptionException('License issuance requires an actor ID.', 'INVALID_ACTOR', 422);
        }

        $ttlSeconds = $this->getValidatedOfflineTtlSeconds();

        return $this->ledger->withBusinessLock($businessId, function ($business, CarbonImmutable $nowUtc) use (
            $businessId,
            $actorType,
            $actorId,
            $canonicalPayload,
            $signatureBase64,
            $idempotencyKey,
            $ttlSeconds,
        ): BusinessLicenseToken {
            $supersededCurrentTokenId = null;

            if ($canonicalPayload !== null && $canonicalPayload !== '') {
                $verified = $this->verifier->verifyForRefreshOrFail(
                    canonicalPayload: $canonicalPayload,
                    signatureBase64: (string) $signatureBase64,
                    atUtc: $nowUtc,
                    expectedBusinessId: $businessId,
                    lockForUpdate: true,
                );

                if ($verified['superseded_by'] instanceof BusinessLicenseToken) {
                    $supersededCurrentTokenId = (string) $verified['superseded_by']->id;
                }
            }

            return $this->refreshOrIssueLockedForBusiness(
                businessId: $businessId,
                actorType: $actorType,
                actorId: $actorId,
                ttlSeconds: $ttlSeconds,
                nowUtc: $nowUtc,
                supersededCurrentTokenId: $supersededCurrentTokenId,
                idempotencyKey: $idempotencyKey,
            );
        }, $atUtc);
    }

    /**
     * Refresh an outdated authentic superseded license cleanly: if the existing unrevoked
     * current token for the active subscription still matches current authoritative key,
     * expiry, features, limits, and active offline window, return it idempotently; otherwise
     * issue a fresh signed token for the active subscription.
     */
    public function refreshOrIssueForBusiness(
        string $businessId,
        string $actorType,
        string $actorId,
        ?string $supersededCurrentTokenId = null,
        ?string $idempotencyKey = null,
        ?CarbonImmutable $atUtc = null,
    ): BusinessLicenseToken {
        if (trim($actorId) === '') {
            throw new SubscriptionException('License issuance requires an actor ID.', 'INVALID_ACTOR', 422);
        }

        $ttlSeconds = $this->getValidatedOfflineTtlSeconds();

        return $this->ledger->withBusinessLock($businessId, function ($business, CarbonImmutable $nowUtc) use (
            $businessId,
            $actorType,
            $actorId,
            $supersededCurrentTokenId,
            $idempotencyKey,
            $ttlSeconds,
        ): BusinessLicenseToken {
            return $this->refreshOrIssueLockedForBusiness(
                businessId: $businessId,
                actorType: $actorType,
                actorId: $actorId,
                ttlSeconds: $ttlSeconds,
                nowUtc: $nowUtc,
                supersededCurrentTokenId: $supersededCurrentTokenId,
                idempotencyKey: $idempotencyKey,
            );
        }, $atUtc);
    }

    private function refreshOrIssueLockedForBusiness(
        string $businessId,
        string $actorType,
        string $actorId,
        int $ttlSeconds,
        CarbonImmutable $nowUtc,
        ?string $supersededCurrentTokenId = null,
        ?string $idempotencyKey = null,
    ): BusinessLicenseToken {
        if ($supersededCurrentTokenId !== null && trim($supersededCurrentTokenId) !== '') {
            $currentActive = BusinessLicenseToken::query()
                ->where('id', $supersededCurrentTokenId)
                ->where('business_id', $businessId)
                ->where('lifecycle_state', BusinessLicenseToken::STATE_ACTIVE)
                ->whereNull('revoked_at')
                ->lockForUpdate()
                ->first();

            if (! $currentActive) {
                throw new SubscriptionException(
                    'Current license token is no longer active for refresh.',
                    'LICENSE_REVOKED',
                    403
                );
            }

            if ($this->isCurrentTokenFreshAndAuthoritativeLocked($businessId, $currentActive, $nowUtc)) {
                return $currentActive;
            }

            // Do not let a stale idempotency_key from a non-active token replay a revoked/superseded row.
            if ($idempotencyKey !== null && $idempotencyKey !== '') {
                $nonActiveWithSameKey = BusinessLicenseToken::query()
                    ->where('business_id', $businessId)
                    ->where('idempotency_key', $idempotencyKey)
                    ->where(function ($q): void {
                        $q->whereNotNull('revoked_at')
                            ->orWhere('lifecycle_state', '!=', BusinessLicenseToken::STATE_ACTIVE);
                    })
                    ->exists();
                if ($nonActiveWithSameKey) {
                    $idempotencyKey = null;
                }
            }
        }

        return $this->issueLockedForBusiness(
            businessId: $businessId,
            actorType: $actorType,
            actorId: $actorId,
            ttlSeconds: $ttlSeconds,
            nowUtc: $nowUtc,
            idempotencyKey: $idempotencyKey,
        );
    }

    private function isCurrentTokenFreshAndAuthoritativeLocked(
        string $businessId,
        BusinessLicenseToken $currentToken,
        CarbonImmutable $nowUtc,
    ): bool {
        $resolved = $this->entitlements->resolveForBusinessLocked($businessId, $nowUtc);
        if (! ($resolved['has_active_subscription'] ?? false) || empty($resolved['active_subscription']['id'])) {
            return false;
        }

        /** @var BusinessSubscription|null $activeSub */
        $activeSub = BusinessSubscription::query()
            ->where('id', (string) $resolved['active_subscription']['id'])
            ->where('business_id', $businessId)
            ->where('active_business_id', $businessId)
            ->first();

        if (! $activeSub
            || ! $activeSub->isActive($nowUtc)
            || (string) $currentToken->business_subscription_id !== (string) $activeSub->id) {
            return false;
        }

        $isPerpetual = $activeSub->isPerpetualSnapshot();
        if ($isPerpetual) {
            if ($activeSub->expires_at !== null || $currentToken->subscription_expires_at !== null) {
                return false;
            }
        } else {
            if ($activeSub->expires_at === null
                || $currentToken->subscription_expires_at === null
                || $currentToken->subscription_expires_at->utc()->getTimestamp() !== $activeSub->expires_at->utc()->getTimestamp()) {
                return false;
            }
        }

        if ($currentToken->offline_valid_until === null || ! $currentToken->offline_valid_until->gt($nowUtc)) {
            return false;
        }

        $signingMaterial = $this->keyManager->resolveActiveSigningMaterial();
        /** @var LicenseSigningKey $activeKey */
        $activeKey = $signingMaterial['key'];
        if ((string) $currentToken->key_id !== (string) $activeKey->key_id) {
            return false;
        }

        $decoded = $this->canonicalizer->decodeAndValidate((string) $currentToken->signed_payload);
        $expectedCanonical = $this->canonicalizer->encodeCanonical(
            $this->canonicalizer->buildPayload(
                licenseId: (string) $decoded['license_id'],
                businessId: $businessId,
                subscriptionId: (string) $activeSub->id,
                subscriptionStatus: (string) $activeSub->status,
                issuedAtUtc: (int) $decoded['issued_at'],
                expiresAtUtc: $isPerpetual ? null : $activeSub->expires_at->utc()->getTimestamp(),
                serverTimeUtc: (int) $decoded['server_time'],
                offlineVerificationTtlSeconds: (int) $decoded['offline_verification_ttl_seconds'],
                tokenVersion: (int) $decoded['token_version'],
                features: $resolved['features'] ?? [],
                limits: $resolved['limits'] ?? [],
                signingKeyId: (string) $activeKey->key_id,
                schemaVersion: $isPerpetual
                    ? LicensePayloadCanonicalizer::SCHEMA_VERSION_PERPETUAL
                    : LicensePayloadCanonicalizer::SCHEMA_VERSION,
                entitlementMode: $isPerpetual ? Plan::MODE_PERPETUAL : null,
            )
        );

        return hash_equals($expectedCanonical, (string) $currentToken->signed_payload);
    }

    private function issueLockedForBusiness(
        string $businessId,
        string $actorType,
        string $actorId,
        int $ttlSeconds,
        CarbonImmutable $nowUtc,
        ?string $idempotencyKey = null,
    ): BusinessLicenseToken {
        if ($idempotencyKey !== null && $idempotencyKey !== '') {
            $existingToken = BusinessLicenseToken::query()
                ->where('business_id', $businessId)
                ->where('idempotency_key', $idempotencyKey)
                ->first();

            if ($existingToken) {
                return $existingToken;
            }
        }

        $resolved = $this->entitlements->resolveForBusinessLocked($businessId, $nowUtc);
        if (! ($resolved['has_active_subscription'] ?? false) || empty($resolved['active_subscription']['id'])) {
            throw new SubscriptionException(
                'Cannot issue license: business has no active subscription.',
                'SUBSCRIPTION_NOT_ELIGIBLE_FOR_LICENSE',
                422
            );
        }

        /** @var BusinessSubscription|null $activeSub */
        $activeSub = BusinessSubscription::query()
            ->where('id', (string) $resolved['active_subscription']['id'])
            ->where('business_id', $businessId)
            ->where('active_business_id', $businessId)
            ->lockForUpdate()
            ->first();

        $isPerpetual = $activeSub?->isPerpetualSnapshot() ?? false;
        if (! $activeSub
            || ! $activeSub->isActive($nowUtc)
            || (! $isPerpetual && $activeSub->expires_at === null)
            || ($isPerpetual && $activeSub->expires_at !== null)) {
            throw new SubscriptionException(
                'Cannot issue license: subscription is not active or has expired.',
                'SUBSCRIPTION_NOT_ELIGIBLE_FOR_LICENSE',
                422
            );
        }

        // Validate active signing key & matching private key BEFORE mutating prior tokens.
        $signingMaterial = $this->keyManager->resolveActiveSigningMaterial();
        /** @var LicenseSigningKey $signingKey */
        $signingKey = $signingMaterial['key'];
        $secretKeyBytes = $signingMaterial['secret_key_bytes'];

        $subscriptionExpiresAt = $isPerpetual ? null : $activeSub->expires_at->utc();
        $ttlValidUntil = $nowUtc->addSeconds($ttlSeconds);
        // Offline verification window remains bounded by TTL (<= 72h) and never exceeds duration expiry when applicable.
        $offlineValidUntil = ($subscriptionExpiresAt !== null && $subscriptionExpiresAt->lt($ttlValidUntil))
            ? $subscriptionExpiresAt
            : $ttlValidUntil;

        $maxVersion = (int) (BusinessLicenseToken::query()
            ->where('business_id', $businessId)
            ->max('token_version') ?? 0);
        $nextVersion = $maxVersion + 1;
        $licenseId = (string) Str::uuid();

        $payload = $this->canonicalizer->buildPayload(
            licenseId: $licenseId,
            businessId: $businessId,
            subscriptionId: (string) $activeSub->id,
            subscriptionStatus: (string) $activeSub->status,
            issuedAtUtc: $nowUtc->getTimestamp(),
            expiresAtUtc: $subscriptionExpiresAt?->getTimestamp(),
            serverTimeUtc: $nowUtc->getTimestamp(),
            offlineVerificationTtlSeconds: $ttlSeconds,
            tokenVersion: $nextVersion,
            features: $resolved['features'] ?? [],
            limits: $resolved['limits'] ?? [],
            signingKeyId: (string) $signingKey->key_id,
            schemaVersion: $isPerpetual
                ? LicensePayloadCanonicalizer::SCHEMA_VERSION_PERPETUAL
                : LicensePayloadCanonicalizer::SCHEMA_VERSION,
            entitlementMode: $isPerpetual ? Plan::MODE_PERPETUAL : null,
        );

        $canonicalBytes = $this->canonicalizer->encodeCanonical($payload);
        $payloadSha256 = $this->canonicalizer->hashCanonical($canonicalBytes);
        $signatureBase64 = $this->keyManager->signCanonicalBytes($canonicalBytes, $secretKeyBytes);

        // Supersede any previously active license versions so only one active version exists per business.
        // Never overwrite existing REVOKED / INVALIDATED / EXPIRED states.
        $priorActiveTokens = BusinessLicenseToken::query()
            ->where('business_id', $businessId)
            ->where('lifecycle_state', BusinessLicenseToken::STATE_ACTIVE)
            ->lockForUpdate()
            ->get();

        foreach ($priorActiveTokens as $priorToken) {
            $priorToken->lifecycle_state = BusinessLicenseToken::STATE_SUPERSEDED;
            $priorToken->superseded_by_token_id = $licenseId;
            $priorToken->revoked_at = $nowUtc;
            $priorToken->revoked_by = $actorId;
            $priorToken->revocation_reason = "Superseded by token_version {$nextVersion}";
            $priorToken->save();
        }

        $token = new BusinessLicenseToken([
            'business_id' => $businessId,
            'business_subscription_id' => (string) $activeSub->id,
            'token_version' => $nextVersion,
            'key_id' => (string) $signingKey->key_id,
            'algorithm' => LicenseSigningKey::ALGORITHM_ED25519,
            'signed_payload' => $canonicalBytes,
            'payload_sha256' => $payloadSha256,
            'signature_base64' => $signatureBase64,
            'issued_at' => $nowUtc,
            'subscription_expires_at' => $subscriptionExpiresAt,
            'offline_valid_until' => $offlineValidUntil,
            'verification_ttl_seconds' => $ttlSeconds,
            'idempotency_key' => ($idempotencyKey !== null && $idempotencyKey !== '') ? $idempotencyKey : null,
            'lifecycle_state' => BusinessLicenseToken::STATE_ACTIVE,
            'superseded_by_token_id' => null,
            'created_at' => $nowUtc,
        ]);
        $token->id = $licenseId;
        $token->save();

        foreach ($priorActiveTokens as $priorToken) {
            $this->ledger->recordAudit(
                businessId: $businessId,
                eventType: 'LICENSE_SUPERSEDED',
                actorType: $actorType,
                actorId: $actorId,
                businessSubscriptionId: (string) $activeSub->id,
                reason: "License superseded by token_version {$nextVersion}",
                previousState: [
                    'old_license_id' => (string) $priorToken->id,
                    'license_id' => (string) $priorToken->id,
                    'old_token_version' => (int) $priorToken->token_version,
                    'token_version' => (int) $priorToken->token_version,
                    'lifecycle_state' => BusinessLicenseToken::STATE_SUPERSEDED,
                    'revoked_at' => $priorToken->revoked_at?->toIso8601String(),
                    'superseded_by_token_id' => $licenseId,
                ],
                newState: [
                    'replacement_license_id' => $licenseId,
                    'license_id' => $licenseId,
                    'replacement_token_version' => $nextVersion,
                    'token_version' => $nextVersion,
                    'lifecycle_state' => BusinessLicenseToken::STATE_ACTIVE,
                    'superseded_by_token_id' => null,
                ],
                occurredAtUtc: $nowUtc,
            );
        }

        $this->ledger->recordAudit(
            businessId: $businessId,
            eventType: 'LICENSE_ISSUED',
            actorType: $actorType,
            actorId: $actorId,
            businessSubscriptionId: (string) $activeSub->id,
            reason: 'Signed offline license issued',
            newState: [
                'license_id' => $licenseId,
                'token_version' => $nextVersion,
                'signing_key_id' => (string) $signingKey->key_id,
                'payload_sha256' => $payloadSha256,
                'offline_verification_ttl_seconds' => $ttlSeconds,
                'offline_valid_until' => $offlineValidUntil->toIso8601String(),
                'subscription_expires_at' => $subscriptionExpiresAt?->toIso8601String(),
                'entitlement_mode' => $activeSub->entitlementMode(),
                'idempotency_key' => $idempotencyKey,
            ],
            occurredAtUtc: $nowUtc,
        );

        return $token->fresh();
    }

    /**
     * Explicitly revoke a license token, preserving the historical token row and audit trail.
     */
    public function revokeLicense(
        string $businessId,
        string $licenseId,
        string $actorType,
        string $actorId,
        string $reason,
        ?CarbonImmutable $atUtc = null,
    ): BusinessLicenseToken {
        if (trim($actorId) === '') {
            throw new SubscriptionException('License revocation requires an actor ID.', 'INVALID_ACTOR', 422);
        }
        if (trim($reason) === '') {
            throw new SubscriptionException('License revocation requires a non-empty reason.', 'REASON_REQUIRED', 422);
        }

        return $this->ledger->withBusinessLock($businessId, function ($business, CarbonImmutable $nowUtc) use (
            $businessId,
            $licenseId,
            $actorType,
            $actorId,
            $reason,
        ): BusinessLicenseToken {
            $token = BusinessLicenseToken::query()
                ->where('id', $licenseId)
                ->where('business_id', $businessId)
                ->lockForUpdate()
                ->first();

            if (! $token) {
                throw new SubscriptionException('License token not found for this business.', 'LICENSE_NOT_FOUND', 404);
            }

            if ($token->isExplicitlyRevoked()) {
                return $token;
            }

            $prevLifecycle = $token->lifecycleState();
            $prevRevokedAt = $token->revoked_at?->toIso8601String();
            $token->lifecycle_state = BusinessLicenseToken::STATE_REVOKED;
            $token->superseded_by_token_id = null;
            $token->revoked_at = $nowUtc;
            $token->revoked_by = $actorId;
            $token->revocation_reason = $reason;
            $token->save();

            $this->ledger->recordAudit(
                businessId: $businessId,
                eventType: 'LICENSE_REVOKED',
                actorType: $actorType,
                actorId: $actorId,
                businessSubscriptionId: $token->business_subscription_id,
                reason: $reason,
                previousState: [
                    'license_id' => (string) $token->id,
                    'token_version' => (int) $token->token_version,
                    'lifecycle_state' => $prevLifecycle,
                    'revoked_at' => $prevRevokedAt,
                ],
                newState: [
                    'license_id' => (string) $token->id,
                    'token_version' => (int) $token->token_version,
                    'lifecycle_state' => BusinessLicenseToken::STATE_REVOKED,
                    'revoked_at' => $nowUtc->toIso8601String(),
                ],
                occurredAtUtc: $nowUtc,
            );

            return $token->fresh();
        }, $atUtc);
    }

    /**
     * Invalidate all active licenses for a business by revoking unrevoked tokens
     * (e.g., on suspension, cancellation, or forced re-verification).
     */
    public function invalidateBusinessLicenses(
        string $businessId,
        string $actorType,
        string $actorId,
        string $reason,
        ?CarbonImmutable $atUtc = null,
    ): int {
        if (trim($actorId) === '') {
            throw new SubscriptionException('License invalidation requires an actor ID.', 'INVALID_ACTOR', 422);
        }
        if (trim($reason) === '') {
            throw new SubscriptionException('License invalidation requires a non-empty reason.', 'REASON_REQUIRED', 422);
        }

        return $this->ledger->withBusinessLock($businessId, function ($business, CarbonImmutable $nowUtc) use (
            $businessId,
            $actorType,
            $actorId,
            $reason,
        ): int {
            return $this->ledger->invalidateBusinessLicensesLocked(
                businessId: $businessId,
                actorType: $actorType,
                actorId: $actorId,
                reason: $reason,
                nowUtc: $nowUtc,
            );
        }, $atUtc);
    }
}
