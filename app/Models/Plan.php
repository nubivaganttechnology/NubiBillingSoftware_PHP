<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Plan extends Model
{
    use SoftDeletes;

    public const VISIBILITY_PUBLIC = 'PUBLIC';

    public const VISIBILITY_PRIVATE = 'PRIVATE';

    public const MODE_DURATION = 'DURATION';

    public const MODE_PERPETUAL = 'PERPETUAL';

    protected $table = 'plans';

    protected $fillable = [
        'code',
        'name',
        'description',
        'visibility',
        'entitlement_mode',
        'target_business_id',
        'price_paise',
        'currency',
        'duration_seconds',
        'plan_version',
        'requires_payment_verification',
        'is_active',
        'sort_order',
        'created_by',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'price_paise' => 'integer',
            'duration_seconds' => 'integer',
            'plan_version' => 'integer',
            'requires_payment_verification' => 'boolean',
            'is_active' => 'boolean',
            'sort_order' => 'integer',
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
            'deleted_at' => 'datetime',
        ];
    }

    public function isPublic(): bool
    {
        return strtoupper((string) $this->visibility) === self::VISIBILITY_PUBLIC;
    }

    public function isPrivate(): bool
    {
        return strtoupper((string) $this->visibility) === self::VISIBILITY_PRIVATE;
    }

    public function entitlementMode(): string
    {
        $mode = strtoupper(trim((string) ($this->entitlement_mode ?? self::MODE_DURATION)));

        return $mode === self::MODE_PERPETUAL ? self::MODE_PERPETUAL : self::MODE_DURATION;
    }

    public function isPerpetual(): bool
    {
        return $this->entitlementMode() === self::MODE_PERPETUAL;
    }

    public function scopePublicActive(Builder $query): Builder
    {
        return $query
            ->where('visibility', self::VISIBILITY_PUBLIC)
            ->whereNull('target_business_id')
            ->where('is_active', true);
    }

    public function scopePrivateForBusiness(Builder $query, string $businessId): Builder
    {
        return $query
            ->where('visibility', self::VISIBILITY_PRIVATE)
            ->where('target_business_id', $businessId);
    }

    public function targetBusiness(): BelongsTo
    {
        return $this->belongsTo(Business::class, 'target_business_id', 'id');
    }

    public function features(): HasMany
    {
        return $this->hasMany(PlanFeature::class, 'plan_id', 'id');
    }

    public function limits(): HasMany
    {
        return $this->hasMany(PlanLimit::class, 'plan_id', 'id');
    }

    public function subscriptions(): HasMany
    {
        return $this->hasMany(BusinessSubscription::class, 'plan_id', 'id');
    }

    public function payments(): HasMany
    {
        return $this->hasMany(SubscriptionPayment::class, 'plan_id', 'id');
    }
}
