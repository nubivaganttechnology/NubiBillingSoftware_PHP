<?php

namespace App\Models;

use App\Casts\UtcDateTime;
use App\Models\Concerns\UsesUtcTimestamps;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class BusinessLicenseToken extends Model
{
    use HasUuids;
    use UsesUtcTimestamps;

    public const STATE_ACTIVE = 'ACTIVE';

    public const STATE_SUPERSEDED = 'SUPERSEDED';

    public const STATE_REVOKED = 'REVOKED';

    public const STATE_INVALIDATED = 'INVALIDATED';

    public const STATE_EXPIRED = 'EXPIRED';

    public const UPDATED_AT = null;

    protected $table = 'business_license_tokens';

    protected $keyType = 'string';

    public $incrementing = false;

    protected $fillable = [
        'business_id',
        'business_subscription_id',
        'token_version',
        'key_id',
        'algorithm',
        'signed_payload',
        'payload_sha256',
        'signature_base64',
        'issued_at',
        'subscription_expires_at',
        'offline_valid_until',
        'verification_ttl_seconds',
        'revoked_at',
        'revoked_by',
        'revocation_reason',
        'idempotency_key',
        'lifecycle_state',
        'superseded_by_token_id',
        'created_at',
    ];

    protected function casts(): array
    {
        return [
            'token_version' => 'integer',
            'verification_ttl_seconds' => 'integer',
            'issued_at' => UtcDateTime::class,
            'subscription_expires_at' => UtcDateTime::class,
            'offline_valid_until' => UtcDateTime::class,
            'revoked_at' => UtcDateTime::class,
            'created_at' => UtcDateTime::class,
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (self $model): void {
            if ($model->lifecycle_state === null) {
                $model->lifecycle_state = $model->revoked_at === null
                    ? self::STATE_ACTIVE
                    : self::STATE_REVOKED;
            }
            if ($model->created_at === null) {
                $model->created_at = CarbonImmutable::now('UTC');
            }
        });
    }

    public function lifecycleState(): string
    {
        $raw = strtoupper(trim((string) ($this->lifecycle_state ?? '')));
        if ($raw !== '') {
            return $raw;
        }

        return $this->revoked_at === null ? self::STATE_ACTIVE : self::STATE_REVOKED;
    }

    public function isSuperseded(): bool
    {
        return $this->lifecycleState() === self::STATE_SUPERSEDED;
    }

    public function isExplicitlyRevoked(): bool
    {
        return $this->lifecycleState() === self::STATE_REVOKED;
    }

    public function isRevoked(): bool
    {
        return $this->revoked_at !== null
            || in_array($this->lifecycleState(), [
                self::STATE_REVOKED,
                self::STATE_INVALIDATED,
                self::STATE_EXPIRED,
            ], true);
    }

    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class, 'business_id', 'id');
    }

    public function subscription(): BelongsTo
    {
        return $this->belongsTo(BusinessSubscription::class, 'business_subscription_id', 'id');
    }

    public function signingKey(): BelongsTo
    {
        return $this->belongsTo(LicenseSigningKey::class, 'key_id', 'key_id');
    }
}
