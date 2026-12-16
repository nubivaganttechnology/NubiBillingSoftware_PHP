<?php

namespace App\Models;

use App\Casts\UtcDateTime;
use App\Models\Concerns\UsesUtcTimestamps;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class BusinessLimitOverride extends Model
{
    use UsesUtcTimestamps;

    protected $table = 'business_limit_overrides';

    protected $fillable = [
        'business_id',
        'limit_key',
        'limit_value',
        'limit_period',
        'override_reason',
        'expires_at',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'limit_value' => 'integer',
            'expires_at' => UtcDateTime::class,
            'created_at' => UtcDateTime::class,
            'updated_at' => UtcDateTime::class,
        ];
    }

    public function scopeActiveAt(Builder $query, ?CarbonImmutable $atUtc = null): Builder
    {
        $nowUtc = ($atUtc ?? CarbonImmutable::now('UTC'))->utc()->format('Y-m-d H:i:s');

        return $query->where(function (Builder $q) use ($nowUtc): void {
            $q->whereNull('expires_at')
                ->orWhere('expires_at', '>', $nowUtc);
        });
    }

    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class, 'business_id', 'id');
    }
}
