<?php

namespace App\Models;

use App\Casts\UtcDateTime;
use App\Models\Concerns\UsesUtcTimestamps;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Public-only Ed25519 signing key registry.
 *
 * Private keys must NEVER be stored in this model or table.
 */
class LicenseSigningKey extends Model
{
    use UsesUtcTimestamps;

    public const UPDATED_AT = null;

    public const ALGORITHM_ED25519 = 'Ed25519';

    public const STATUS_ACTIVE = 'ACTIVE';

    public const STATUS_RETIRED = 'RETIRED';

    public const STATUS_REVOKED = 'REVOKED';

    protected $table = 'license_signing_keys';

    protected $fillable = [
        'key_id',
        'algorithm',
        'public_key_base64',
        'status',
        'activated_at',
        'retired_at',
        'revoked_at',
        'revocation_reason',
        'created_at',
    ];

    /**
     * Synchronize the unique active_slot invariant with the ACTIVE status.
     */
    public function syncActiveSlot(): static
    {
        $this->active_slot = strtoupper((string) $this->status) === self::STATUS_ACTIVE
            ? self::STATUS_ACTIVE
            : null;

        return $this;
    }

    protected function casts(): array
    {
        return [
            'activated_at' => UtcDateTime::class,
            'retired_at' => UtcDateTime::class,
            'revoked_at' => UtcDateTime::class,
            'created_at' => UtcDateTime::class,
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (self $model): void {
            if ($model->activated_at === null) {
                $model->activated_at = CarbonImmutable::now('UTC');
            }
            if ($model->created_at === null) {
                $model->created_at = CarbonImmutable::now('UTC');
            }
        });
    }

    public function isVerifiable(): bool
    {
        return in_array(strtoupper((string) $this->status), [self::STATUS_ACTIVE, self::STATUS_RETIRED], true);
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_ACTIVE);
    }

    public function scopeVerifiable(Builder $query): Builder
    {
        return $query->whereIn('status', [self::STATUS_ACTIVE, self::STATUS_RETIRED]);
    }

    public function tokens(): HasMany
    {
        return $this->hasMany(BusinessLicenseToken::class, 'key_id', 'key_id');
    }
}
