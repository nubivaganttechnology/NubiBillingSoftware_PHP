<?php

namespace App\Services\Subscription;

use App\Exceptions\SubscriptionException;
use App\Models\Plan;
use JsonException;

/**
 * Deterministic canonical serializer and SHA-256 hasher for signed offline license payloads.
 */
class LicensePayloadCanonicalizer
{
    public const SCHEMA_VERSION = 1;

    public const SCHEMA_VERSION_PERPETUAL = 2;

    /**
     * Required top-level keys in schema_version 1 (duration subscriptions).
     *
     * @var list<string>
     */
    public const REQUIRED_KEYS_V1 = [
        'schema_version',
        'license_id',
        'business_id',
        'subscription_id',
        'subscription_status',
        'issued_at',
        'expires_at',
        'server_time',
        'offline_verification_ttl_seconds',
        'token_version',
        'features',
        'limits',
        'signing_key_id',
    ];

    /**
     * Required top-level keys in schema_version 2 (enterprise perpetual licences).
     *
     * @var list<string>
     */
    public const REQUIRED_KEYS_V2 = [
        'schema_version',
        'entitlement_mode',
        'license_id',
        'business_id',
        'subscription_id',
        'subscription_status',
        'issued_at',
        'expires_at',
        'server_time',
        'offline_verification_ttl_seconds',
        'token_version',
        'features',
        'limits',
        'signing_key_id',
    ];

    /**
     * Build a normalized, canonically ordered payload array from authoritative subscription state.
     *
     * @param  array<string, bool>  $features
     * @param  array<string, array{value: ?int, period: ?string}>  $limits
     * @return array<string, mixed>
     */
    public function buildPayload(
        string $licenseId,
        string $businessId,
        string $subscriptionId,
        string $subscriptionStatus,
        int $issuedAtUtc,
        ?int $expiresAtUtc,
        int $serverTimeUtc,
        int $offlineVerificationTtlSeconds,
        int $tokenVersion,
        array $features,
        array $limits,
        string $signingKeyId,
        int $schemaVersion = self::SCHEMA_VERSION,
        ?string $entitlementMode = null,
    ): array {
        if (! in_array($schemaVersion, [self::SCHEMA_VERSION, self::SCHEMA_VERSION_PERPETUAL], true)) {
            throw new SubscriptionException(
                'Unsupported license payload schema version.',
                'UNSUPPORTED_SCHEMA_VERSION',
                422
            );
        }

        if ($schemaVersion === self::SCHEMA_VERSION_PERPETUAL) {
            if (strtoupper(trim((string) $entitlementMode)) !== Plan::MODE_PERPETUAL || $expiresAtUtc !== null) {
                throw new SubscriptionException(
                    'Perpetual license payloads require PERPETUAL entitlement_mode and null expires_at.',
                    'MALFORMED_PAYLOAD',
                    422
                );
            }
        } elseif ($expiresAtUtc === null) {
            throw new SubscriptionException(
                'Duration subscription license payloads require integer expires_at.',
                'MALFORMED_PAYLOAD',
                422
            );
        }
        ksort($features, SORT_STRING);
        $normalizedFeatures = [];
        foreach ($features as $key => $enabled) {
            if (! is_string($key) || $key === '' || ! is_bool($enabled)) {
                throw new SubscriptionException(
                    'License payload features must map non-empty keys to strict booleans.',
                    'MALFORMED_PAYLOAD',
                    422
                );
            }
            $normalizedFeatures[$key] = $enabled;
        }

        ksort($limits, SORT_STRING);
        $normalizedLimits = [];
        foreach ($limits as $key => $limit) {
            if (! is_string($key) || $key === '' || ! is_array($limit)) {
                throw new SubscriptionException(
                    'License payload limits must map non-empty keys to limit entries.',
                    'MALFORMED_PAYLOAD',
                    422
                );
            }
            $period = $limit['period'] ?? null;
            $value = $limit['value'] ?? null;
            if ((! is_null($period) && (! is_string($period) || trim($period) === ''))
                || (! is_null($value) && ! is_int($value))) {
                throw new SubscriptionException(
                    'License payload limit entry has invalid period or value type.',
                    'MALFORMED_PAYLOAD',
                    422
                );
            }
            $entry = [
                'period' => $period,
                'value' => $value,
            ];
            ksort($entry, SORT_STRING);
            $normalizedLimits[$key] = $entry;
        }

        $payload = [
            'schema_version' => $schemaVersion,
            'license_id' => $licenseId,
            'business_id' => $businessId,
            'subscription_id' => $subscriptionId,
            'subscription_status' => strtoupper($subscriptionStatus),
            'issued_at' => $issuedAtUtc,
            'expires_at' => $expiresAtUtc,
            'server_time' => $serverTimeUtc,
            'offline_verification_ttl_seconds' => $offlineVerificationTtlSeconds,
            'token_version' => $tokenVersion,
            'features' => $normalizedFeatures,
            'limits' => $normalizedLimits,
            'signing_key_id' => $signingKeyId,
        ];

        if ($schemaVersion === self::SCHEMA_VERSION_PERPETUAL) {
            $payload['entitlement_mode'] = Plan::MODE_PERPETUAL;
        }

        ksort($payload, SORT_STRING);

        return $payload;
    }

    /**
     * Deterministically encode the license payload into canonical UTF-8 JSON bytes.
     * Empty features/limits maps serialize as JSON objects `{}` rather than arrays `[]`.
     *
     * @param  array<string, mixed>  $payload
     */
    public function encodeCanonical(array $payload): string
    {
        $sorted = $this->sortRecursive($payload);

        foreach (['features', 'limits'] as $mapKey) {
            if (array_key_exists($mapKey, $sorted) && is_array($sorted[$mapKey]) && $sorted[$mapKey] === []) {
                $sorted[$mapKey] = (object) [];
            }
        }

        try {
            return json_encode(
                $sorted,
                JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR
            );
        } catch (JsonException $e) {
            throw new SubscriptionException(
                'Unable to encode canonical license payload.',
                'CANONICAL_ENCODE_FAILED',
                500
            );
        }
    }

    /**
     * Compute SHA-256 hex digest of the canonical payload bytes.
     */
    public function hashCanonical(string $canonicalBytes): string
    {
        return hash('sha256', $canonicalBytes);
    }

    /**
     * Decode and structurally validate a canonical JSON payload string.
     *
     * @return array<string, mixed>
     */
    public function decodeAndValidate(string $canonicalBytes): array
    {
        if (trim($canonicalBytes) === '') {
            throw new SubscriptionException('License payload is empty.', 'MALFORMED_PAYLOAD', 422);
        }

        try {
            $decoded = json_decode($canonicalBytes, true, 16, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new SubscriptionException('License payload is not valid JSON.', 'MALFORMED_PAYLOAD', 422);
        }

        if (! is_array($decoded) || array_is_list($decoded)) {
            throw new SubscriptionException('License payload must be a JSON object.', 'MALFORMED_PAYLOAD', 422);
        }

        $schemaVersion = $decoded['schema_version'] ?? null;
        if (! is_int($schemaVersion)
            || ! in_array($schemaVersion, [self::SCHEMA_VERSION, self::SCHEMA_VERSION_PERPETUAL], true)) {
            throw new SubscriptionException(
                'Unsupported license payload schema version.',
                'UNSUPPORTED_SCHEMA_VERSION',
                422
            );
        }

        $requiredKeys = $schemaVersion === self::SCHEMA_VERSION_PERPETUAL
            ? self::REQUIRED_KEYS_V2
            : self::REQUIRED_KEYS_V1;

        foreach ($requiredKeys as $requiredKey) {
            if (! array_key_exists($requiredKey, $decoded)) {
                throw new SubscriptionException(
                    "Missing required license payload field '{$requiredKey}'.",
                    'MALFORMED_PAYLOAD',
                    422
                );
            }
        }

        $unexpectedKeys = array_diff(array_keys($decoded), $requiredKeys);
        if ($unexpectedKeys !== []) {
            throw new SubscriptionException(
                'Unexpected top-level field in license payload.',
                'UNEXPECTED_PAYLOAD_FIELD',
                422
            );
        }

        if (! is_string($decoded['license_id']) || $decoded['license_id'] === ''
            || ! is_string($decoded['business_id']) || $decoded['business_id'] === ''
            || ! is_string($decoded['subscription_id']) || $decoded['subscription_id'] === ''
            || ! is_string($decoded['subscription_status']) || $decoded['subscription_status'] === ''
            || ! is_string($decoded['signing_key_id']) || $decoded['signing_key_id'] === '') {
            throw new SubscriptionException('Invalid string identifier in license payload.', 'MALFORMED_PAYLOAD', 422);
        }

        if ($schemaVersion === self::SCHEMA_VERSION_PERPETUAL) {
            if ($decoded['entitlement_mode'] !== Plan::MODE_PERPETUAL || $decoded['expires_at'] !== null) {
                throw new SubscriptionException(
                    'Perpetual license payload must have PERPETUAL entitlement_mode and null expires_at.',
                    'MALFORMED_PAYLOAD',
                    422
                );
            }
        } elseif (! is_int($decoded['expires_at'])) {
            throw new SubscriptionException('Invalid numeric timestamp or version in license payload.', 'MALFORMED_PAYLOAD', 422);
        }

        if (! is_int($decoded['issued_at'])
            || ! is_int($decoded['server_time'])
            || ! is_int($decoded['offline_verification_ttl_seconds'])
            || ! is_int($decoded['token_version'])
            || $decoded['token_version'] < 1) {
            throw new SubscriptionException('Invalid numeric timestamp or version in license payload.', 'MALFORMED_PAYLOAD', 422);
        }

        if (! is_array($decoded['features']) || ! is_array($decoded['limits'])) {
            throw new SubscriptionException('Invalid features or limits structure in license payload.', 'MALFORMED_PAYLOAD', 422);
        }

        if ($decoded['features'] !== [] && array_is_list($decoded['features'])) {
            throw new SubscriptionException('License payload features must be an object map.', 'MALFORMED_PAYLOAD', 422);
        }

        foreach ($decoded['features'] as $featureKey => $featureEnabled) {
            if (! is_string($featureKey) || trim($featureKey) === '' || ! is_bool($featureEnabled)) {
                throw new SubscriptionException(
                    'License payload features must contain strict boolean values.',
                    'INVALID_FEATURE_VALUE',
                    422
                );
            }
        }

        if ($decoded['limits'] !== [] && array_is_list($decoded['limits'])) {
            throw new SubscriptionException('License payload limits must be an object map.', 'MALFORMED_PAYLOAD', 422);
        }

        foreach ($decoded['limits'] as $limitKey => $limitEntry) {
            if (! is_string($limitKey) || trim($limitKey) === '' || ! is_array($limitEntry)) {
                throw new SubscriptionException(
                    'License payload limit entry must be an object.',
                    'INVALID_LIMIT_ENTRY',
                    422
                );
            }

            if (count($limitEntry) !== 2
                || ! array_key_exists('period', $limitEntry)
                || ! array_key_exists('value', $limitEntry)) {
                throw new SubscriptionException(
                    'License payload limit entry must contain exactly period and value fields.',
                    'UNEXPECTED_LIMIT_FIELD',
                    422
                );
            }

            $period = $limitEntry['period'];
            $value = $limitEntry['value'];

            if ($period !== null && (! is_string($period) || trim($period) === '')) {
                throw new SubscriptionException(
                    'License payload limit period must be null or a non-empty string.',
                    'INVALID_LIMIT_PERIOD',
                    422
                );
            }

            if ($value !== null && ! is_int($value)) {
                throw new SubscriptionException(
                    'License payload limit value must be null or an integer.',
                    'INVALID_LIMIT_VALUE',
                    422
                );
            }
        }

        return $decoded;
    }

    /**
     * @param  array<mixed>  $data
     * @return array<mixed>
     */
    private function sortRecursive(array $data): array
    {
        if (array_is_list($data)) {
            return array_map(
                fn (mixed $item): mixed => is_array($item) ? $this->sortRecursive($item) : $item,
                $data
            );
        }

        ksort($data, SORT_STRING);
        foreach ($data as $key => $value) {
            if (is_array($value)) {
                $data[$key] = $this->sortRecursive($value);
            }
        }

        return $data;
    }
}
