<?php

namespace App\Services\Subscription;

use App\Exceptions\SubscriptionException;
use App\Models\BusinessLicenseToken;
use App\Models\BusinessSubscription;
use App\Models\LicenseSigningKey;
use App\Models\Plan;
use Carbon\CarbonImmutable;

/**
 * Fail-closed server-side verifier for Ed25519-signed offline licenses.
 */
class SubscriptionLicenseVerifier
{
    public function __construct(
        private readonly LicensePayloadCanonicalizer $canonicalizer,
        private readonly Ed25519KeyManager $keyManager,
    ) {}

    /**
     * Verify a canonical license payload and detached Ed25519 signature.
     * Fails closed on any structural, cryptographic, revocation, version, or expiry check.
     *
     * @return array{payload: array<string, mixed>, token: BusinessLicenseToken, signing_key: LicenseSigningKey}
     */
    public function verifyOrFail(
        string $canonicalPayload,
        string $signatureBase64,
        ?CarbonImmutable $atUtc = null,
        bool $enforceOfflineWindow = true,
    ): array {
        $verified = $this->verifyBaseTokenOrFail(
            canonicalPayload: $canonicalPayload,
            signatureBase64: $signatureBase64,
            atUtc: $atUtc,
            enforceOfflineWindow: $enforceOfflineWindow,
        );

        /** @var BusinessLicenseToken $token */
        $token = $verified['token'];
        /** @var BusinessSubscription|null $subscription */
        $subscription = $verified['subscription'];
        $decoded = $verified['payload'];
        $nowUtc = $verified['now_utc'];

        if ($token->isRevoked()) {
            throw new SubscriptionException(
                'License token has been revoked.',
                'LICENSE_REVOKED',
                403
            );
        }

        // Prevent replaying any superseded token version even if imported later.
        $latestVersion = (int) (BusinessLicenseToken::query()
            ->where('business_id', (string) $decoded['business_id'])
            ->max('token_version') ?? 0);

        if ((int) $decoded['token_version'] < $latestVersion) {
            throw new SubscriptionException(
                'License token version has been superseded.',
                'TOKEN_VERSION_SUPERSEDED',
                403
            );
        }

        if (! $subscription
            || (string) $subscription->active_business_id !== (string) $decoded['business_id']
            || ! $subscription->isActive($nowUtc)) {
            throw new SubscriptionException(
                'Underlying business subscription is no longer active.',
                'SUBSCRIPTION_NOT_ACTIVE',
                403
            );
        }

        return [
            'payload' => $decoded,
            'token' => $token,
            'signing_key' => $verified['signing_key'],
        ];
    }

    /**
     * Verify a client-presented license specifically during authenticated online refresh.
     * Rejects revoked, tampered, expired, mismatched, or unauthorized tokens while allowing
     * an authentic outdated token superseded solely by newer issuance on the same active
     * subscription to exchange cleanly for the current valid license.
     *
     * @return array{
     *     payload: array<string, mixed>,
     *     token: BusinessLicenseToken,
     *     signing_key: LicenseSigningKey,
     *     subscription: BusinessSubscription,
     *     superseded_by: ?BusinessLicenseToken
     * }
     */
    public function verifyForRefreshOrFail(
        string $canonicalPayload,
        string $signatureBase64,
        ?CarbonImmutable $atUtc = null,
        ?string $expectedBusinessId = null,
        bool $lockForUpdate = false,
    ): array {
        $verified = $this->verifyBaseTokenOrFail(
            canonicalPayload: $canonicalPayload,
            signatureBase64: $signatureBase64,
            atUtc: $atUtc,
            enforceOfflineWindow: false,
            expectedBusinessId: $expectedBusinessId,
            lockForUpdate: $lockForUpdate,
        );

        /** @var BusinessLicenseToken $token */
        $token = $verified['token'];
        /** @var BusinessSubscription|null $subscription */
        $subscription = $verified['subscription'];
        $decoded = $verified['payload'];
        $nowUtc = $verified['now_utc'];

        $latestVersion = (int) (BusinessLicenseToken::query()
            ->where('business_id', (string) $decoded['business_id'])
            ->max('token_version') ?? 0);

        if ($token->isRevoked()) {
            $subscriptionActive = $subscription
                && (string) $subscription->active_business_id === (string) $decoded['business_id']
                && $subscription->isActive($nowUtc);

            $currentActive = ($subscriptionActive && $token->revoked_at !== null && $token->isSuperseded())
                ? $this->resolveSupersededRefreshTarget($token, $subscription, $nowUtc, $lockForUpdate)
                : null;

            if (! $currentActive) {
                throw new SubscriptionException(
                    'License token has been revoked.',
                    'LICENSE_REVOKED',
                    403
                );
            }

            return [
                'payload' => $decoded,
                'token' => $token,
                'signing_key' => $verified['signing_key'],
                'subscription' => $subscription,
                'superseded_by' => $currentActive,
            ];
        }

        if ((int) $decoded['token_version'] < $latestVersion) {
            throw new SubscriptionException(
                'License token version has been superseded.',
                'TOKEN_VERSION_SUPERSEDED',
                403
            );
        }

        if (! $subscription
            || (string) $subscription->active_business_id !== (string) $decoded['business_id']
            || ! $subscription->isActive($nowUtc)) {
            throw new SubscriptionException(
                'Underlying business subscription is no longer active.',
                'SUBSCRIPTION_NOT_ACTIVE',
                403
            );
        }

        return [
            'payload' => $decoded,
            'token' => $token,
            'signing_key' => $verified['signing_key'],
            'subscription' => $subscription,
            'superseded_by' => null,
        ];
    }

    /**
     * Core structural, cryptographic, key-status, expiry, and subscription checks shared by
     * standalone verification and authenticated refresh verification.
     *
     * @return array{
     *     payload: array<string, mixed>,
     *     token: BusinessLicenseToken,
     *     signing_key: LicenseSigningKey,
     *     subscription: BusinessSubscription,
     *     now_utc: CarbonImmutable
     * }
     */
    private function verifyBaseTokenOrFail(
        string $canonicalPayload,
        string $signatureBase64,
        ?CarbonImmutable $atUtc = null,
        bool $enforceOfflineWindow = true,
        ?string $expectedBusinessId = null,
        bool $lockForUpdate = false,
    ): array {
        $nowUtc = ($atUtc ?? CarbonImmutable::now('UTC'))->utc();
        $nowTs = $nowUtc->getTimestamp();

        $decoded = $this->canonicalizer->decodeAndValidate($canonicalPayload);
        $reCanonicalized = $this->canonicalizer->encodeCanonical($decoded);

        if (! hash_equals($reCanonicalized, $canonicalPayload)) {
            throw new SubscriptionException(
                'License payload is not in canonical byte form.',
                'NON_CANONICAL_PAYLOAD',
                422
            );
        }

        if ($expectedBusinessId !== null && (string) ($decoded['business_id'] ?? '') !== $expectedBusinessId) {
            throw new SubscriptionException(
                'Submitted license token does not belong to the requested business.',
                'CROSS_BUSINESS_LICENSE_REJECTED',
                403
            );
        }

        $signingKey = LicenseSigningKey::query()
            ->where('key_id', (string) $decoded['signing_key_id'])
            ->first();

        if (! $signingKey) {
            throw new SubscriptionException(
                'Signing key for this license was not found.',
                'SIGNING_KEY_NOT_FOUND',
                403
            );
        }

        if (strtoupper((string) $signingKey->status) === LicenseSigningKey::STATUS_REVOKED) {
            throw new SubscriptionException(
                'Signing key for this license has been revoked.',
                'SIGNING_KEY_REVOKED',
                403
            );
        }

        if (! $signingKey->isVerifiable()) {
            throw new SubscriptionException(
                'Signing key is not eligible for verification.',
                'SIGNING_KEY_INVALID',
                403
            );
        }

        if (! $this->keyManager->verifySignature($canonicalPayload, $signatureBase64, (string) $signingKey->public_key_base64)) {
            throw new SubscriptionException(
                'Ed25519 license signature verification failed.',
                'INVALID_SIGNATURE',
                403
            );
        }

        $tokenQuery = BusinessLicenseToken::query()
            ->where('id', (string) $decoded['license_id'])
            ->where('business_id', (string) $decoded['business_id']);
        if ($lockForUpdate) {
            $tokenQuery->lockForUpdate();
        }
        $token = $tokenQuery->first();

        if (! $token) {
            throw new SubscriptionException(
                'Issued license record was not found for this business.',
                'LICENSE_NOT_FOUND',
                404
            );
        }

        $computedSha256 = $this->canonicalizer->hashCanonical($canonicalPayload);
        if (! hash_equals((string) $token->payload_sha256, $computedSha256)
            || ! hash_equals((string) $token->signed_payload, $canonicalPayload)) {
            throw new SubscriptionException(
                'License payload hash or stored canonical bytes do not match.',
                'PAYLOAD_HASH_MISMATCH',
                403
            );
        }

        if ((string) $token->business_subscription_id !== (string) $decoded['subscription_id']
            || (int) $token->token_version !== (int) $decoded['token_version']
            || (string) $token->key_id !== (string) $decoded['signing_key_id']) {
            throw new SubscriptionException(
                'License metadata is inconsistent with the issued token record.',
                'LICENSE_METADATA_MISMATCH',
                403
            );
        }

        $isPerpetualPayload = (int) ($decoded['schema_version'] ?? LicensePayloadCanonicalizer::SCHEMA_VERSION)
            === LicensePayloadCanonicalizer::SCHEMA_VERSION_PERPETUAL;

        if (! $isPerpetualPayload) {
            if ($decoded['issued_at'] > $decoded['expires_at']) {
                throw new SubscriptionException(
                    'License timestamps are inconsistent.',
                    'INVALID_LICENSE_TIMESTAMPS',
                    422
                );
            }

            if ($nowTs >= $decoded['expires_at']) {
                throw new SubscriptionException(
                    'License subscription validity has expired.',
                    'LICENSE_EXPIRED',
                    403
                );
            }
        }

        if ($decoded['offline_verification_ttl_seconds'] <= 0) {
            throw new SubscriptionException(
                'License offline verification TTL must be positive.',
                'INVALID_OFFLINE_TTL',
                422
            );
        }

        if ($decoded['offline_verification_ttl_seconds'] > 259200) {
            throw new SubscriptionException(
                'License offline verification TTL must not exceed 259200 seconds (72 hours).',
                'INVALID_OFFLINE_TTL',
                422
            );
        }

        if ($enforceOfflineWindow) {
            $ttlDeadline = $decoded['issued_at'] + $decoded['offline_verification_ttl_seconds'];
            $offlineDeadline = $isPerpetualPayload
                ? $ttlDeadline
                : min($decoded['expires_at'], $ttlDeadline);
            if ($nowTs >= $offlineDeadline) {
                throw new SubscriptionException(
                    'Offline verification window has expired; server re-verification is required.',
                    'OFFLINE_VERIFICATION_WINDOW_EXPIRED',
                    403
                );
            }
        }

        $subscriptionQuery = BusinessSubscription::query()
            ->where('id', (string) $decoded['subscription_id'])
            ->where('business_id', (string) $decoded['business_id']);
        if ($lockForUpdate) {
            $subscriptionQuery->lockForUpdate();
        }
        $subscription = $subscriptionQuery->first();

        if ($subscription) {
            if ($isPerpetualPayload) {
                if (! $subscription->isPerpetualSnapshot()
                    || $subscription->expires_at !== null
                    || $token->subscription_expires_at !== null) {
                    throw new SubscriptionException(
                        'Perpetual license payload metadata does not match the underlying entitlement.',
                        'LICENSE_METADATA_MISMATCH',
                        403
                    );
                }
            } elseif ($subscription->isPerpetualSnapshot()) {
                throw new SubscriptionException(
                    'Duration license payload cannot be verified against a perpetual entitlement.',
                    'LICENSE_METADATA_MISMATCH',
                    403
                );
            }
        }

        return [
            'payload' => $decoded,
            'token' => $token,
            'signing_key' => $signingKey,
            'subscription' => $subscription,
            'now_utc' => $nowUtc,
        ];
    }

    /**
     * Determine whether an authentic prior token with explicit SUPERSEDED lifecycle state
     * has an active, unrevoked replacement token on the same active subscription.
     * Authorization relies strictly on persisted token/subscription/key state (never audit-log absence).
     */
    private function resolveSupersededRefreshTarget(
        BusinessLicenseToken $presentedToken,
        BusinessSubscription $activeSub,
        CarbonImmutable $nowUtc,
        bool $lockForUpdate = false,
    ): ?BusinessLicenseToken {
        if (! $presentedToken->isSuperseded()) {
            return null;
        }

        $tokenId = (string) $presentedToken->id;

        $currentQuery = BusinessLicenseToken::query()
            ->where('business_id', (string) $presentedToken->business_id)
            ->where('business_subscription_id', (string) $activeSub->id)
            ->where('lifecycle_state', BusinessLicenseToken::STATE_ACTIVE)
            ->whereNull('revoked_at')
            ->orderByDesc('token_version');
        if ($lockForUpdate) {
            $currentQuery->lockForUpdate();
        }
        $currentActive = $currentQuery->first();

        if (! $currentActive
            || (string) $currentActive->id === $tokenId
            || (int) $currentActive->token_version <= (int) $presentedToken->token_version) {
            return null;
        }

        if ($activeSub->isPerpetualSnapshot()) {
            if ($currentActive->subscription_expires_at !== null || $activeSub->expires_at !== null) {
                return null;
            }
        } elseif ($currentActive->subscription_expires_at === null
            || $nowUtc->gte($currentActive->subscription_expires_at->utc())) {
            return null;
        }

        $currentKey = LicenseSigningKey::query()
            ->where('key_id', (string) $currentActive->key_id)
            ->first();

        if (! $currentKey
            || strtoupper((string) $currentKey->status) === LicenseSigningKey::STATUS_REVOKED
            || ! $currentKey->isVerifiable()) {
            return null;
        }

        return $currentActive;
    }

    /**
     * Non-throwing wrapper returning structured verification status.
     *
     * @return array{valid: bool, error_code: ?string, reason: ?string, payload: ?array<string, mixed>, token: ?BusinessLicenseToken}
     */
    public function verify(
        string $canonicalPayload,
        string $signatureBase64,
        ?CarbonImmutable $atUtc = null,
        bool $enforceOfflineWindow = true,
    ): array {
        try {
            $result = $this->verifyOrFail($canonicalPayload, $signatureBase64, $atUtc, $enforceOfflineWindow);

            return [
                'valid' => true,
                'error_code' => null,
                'reason' => null,
                'payload' => $result['payload'],
                'token' => $result['token'],
            ];
        } catch (SubscriptionException $e) {
            return [
                'valid' => false,
                'error_code' => $e->errorCode,
                'reason' => $e->getMessage(),
                'payload' => null,
                'token' => null,
            ];
        }
    }
}
