<?php

namespace App\Models;

use App\Casts\UtcDateTime;
use App\Models\Concerns\PreventsMutation;
use App\Models\Concerns\UsesUtcTimestamps;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class BusinessSubscriptionLimit extends Model
{
    use PreventsMutation;
    use UsesUtcTimestamps;

    public const UPDATED_AT = null;

    protected $table = 'business_subscription_limits';

    protected $fillable = [
        'business_subscription_id',
        'limit_key',
        'limit_value',
        'limit_period',
        'created_at',
    ];

    protected function casts(): array
    {
        return [
            'limit_value' => 'integer',
            'created_at' => UtcDateTime::class,
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (self $model): void {
            if ($model->created_at === null) {
                $model->created_at = CarbonImmutable::now('UTC');
            }
        });
    }

    public function subscription(): BelongsTo
    {
        return $this->belongsTo(BusinessSubscription::class, 'business_subscription_id', 'id');
    }
}
