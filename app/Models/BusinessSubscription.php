<?php

namespace App\Models;

use App\Casts\UtcDateTime;
use App\Models\Concerns\UsesUtcTimestamps;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class BusinessSubscription extends Model
{
    use HasUuids;
    use UsesUtcTimestamps;

    public const STATUS_PENDING_PAYMENT = 'PENDING_PAYMENT';

    public const STATUS_SCHEDULED = 'SCHEDULED';

    public const STATUS_UNUSED = 'UNUSED';

    public const STATUS_ACTIVE = 'ACTIVE';

    public const STATUS_SUSPENDED = 'SUSPENDED';

    public const STATUS_PAUSED = 'PAUSED';

    public const STATUS_TERMINATED = 'TERMINATED';

    public const STATUS_EXPIRED = 'EXPIRED';

    public const STATUS_CANCELLED = 'CANCELLED';

    public const SOURCE_ONLINE_CUSTOMER = 'ONLINE_CUSTOMER';

    public const SOURCE_SUPERUSER_ADMIN = 'SUPERUSER_ADMIN';

    public const SOURCE_SYSTEM_EXPIRY = 'SYSTEM_EXPIRY';

    protected $table = 'business_subscriptions';

    protected $keyType = 'string';

    public $incrementing = false;

    /**
     * Invariant fields (id, active_business_id, version) are excluded from mass assignment.
     *
     * @var list<string>
     */
    protected $fillable = [
        'business_id',
        'plan_id',
        'plan_code_snapshot',
        'plan_name_snapshot',
        'plan_visibility_snapshot',
        'entitlement_mode_snapshot',
        'target_business_id_snapshot',
        'plan_version_snapshot',
        'price_paise_snapshot',
        'currency_snapshot',
        'duration_seconds_snapshot',
        'snapshot_locked_at',
        'status',
        'queue_sequence',
        'purchased_at',
        'activated_at',
        'starts_at',
        'expires_at',
        'terminated_at',
        'expired_at',
        'paused_at',
        'resumed_at',
        'remaining_seconds_at_pause',
        'paused_by_subscription_id',
        'cancelled_at',
        'cancellation_reason',
        'selected_by_actor_type',
        'selected_by_actor_id',
        'switch_reason',
        'terminated_by_subscription_id',
        'source_channel',
        'idempotency_key',
    ];

    protected function casts(): array
    {
        return [
            'plan_id' => 'integer',
            'plan_version_snapshot' => 'integer',
            'price_paise_snapshot' => 'integer',
            'duration_seconds_snapshot' => 'integer',
            'queue_sequence' => 'integer',
            'remaining_seconds_at_pause' => 'integer',
            'version' => 'integer',
            'snapshot_locked_at' => UtcDateTime::class,
            'purchased_at' => UtcDateTime::class,
            'activated_at' => UtcDateTime::class,
            'starts_at' => UtcDateTime::class,
            'expires_at' => UtcDateTime::class,
            'terminated_at' => UtcDateTime::class,
            'expired_at' => UtcDateTime::class,
            'paused_at' => UtcDateTime::class,
            'resumed_at' => UtcDateTime::class,
            'cancelled_at' => UtcDateTime::class,
            'created_at' => UtcDateTime::class,
            'updated_at' => UtcDateTime::class,
        ];
    }

    /**
     * Synchronize the unique active_business_id slot with the ACTIVE status invariant.
     */
    public function syncActiveSlot(): static
    {
        $this->active_business_id = strtoupper((string) $this->status) === self::STATUS_ACTIVE
            ? (string) $this->business_id
            : null;

        return $this;
    }

    public function isActive(?CarbonImmutable $atUtc = null): bool
    {
        if (strtoupper((string) $this->status) !== self::STATUS_ACTIVE) {
            return false;
        }

        if ($this->expires_at === null) {
            return true;
        }

        $now = ($atUtc ?? CarbonImmutable::now('UTC'))->utc();

        return $now->lt($this->expires_at);
    }

    public function isPublicSnapshot(): bool
    {
        return strtoupper((string) $this->plan_visibility_snapshot) === Plan::VISIBILITY_PUBLIC;
    }

    public function isPrivateSnapshot(): bool
    {
        return strtoupper((string) $this->plan_visibility_snapshot) === Plan::VISIBILITY_PRIVATE;
    }

    public function entitlementMode(): string
    {
        $mode = strtoupper(trim((string) ($this->entitlement_mode_snapshot ?? Plan::MODE_DURATION)));

        return $mode === Plan::MODE_PERPETUAL ? Plan::MODE_PERPETUAL : Plan::MODE_DURATION;
    }

    public function isPerpetualSnapshot(): bool
    {
        return $this->entitlementMode() === Plan::MODE_PERPETUAL;
    }

    public function scopeForBusiness(Builder $query, string $businessId): Builder
    {
        return $query->where('business_id', $businessId);
    }

    public function scopeOrderedQueue(Builder $query): Builder
    {
        return $query->orderBy('queue_sequence');
    }

    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class, 'business_id', 'id');
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(Plan::class, 'plan_id', 'id');
    }

    public function featureSnapshots(): HasMany
    {
        return $this->hasMany(BusinessSubscriptionFeature::class, 'business_subscription_id', 'id');
    }

    public function limitSnapshots(): HasMany
    {
        return $this->hasMany(BusinessSubscriptionLimit::class, 'business_subscription_id', 'id');
    }

    public function payments(): HasMany
    {
        return $this->hasMany(SubscriptionPayment::class, 'business_subscription_id', 'id');
    }

    public function auditLogs(): HasMany
    {
        return $this->hasMany(SubscriptionAuditLog::class, 'business_subscription_id', 'id');
    }

    public function licenseTokens(): HasMany
    {
        return $this->hasMany(BusinessLicenseToken::class, 'business_subscription_id', 'id');
    }

    public function pausedBySubscription(): BelongsTo
    {
        return $this->belongsTo(self::class, 'paused_by_subscription_id', 'id');
    }

    public function terminatedBySubscription(): BelongsTo
    {
        return $this->belongsTo(self::class, 'terminated_by_subscription_id', 'id');
    }
}
