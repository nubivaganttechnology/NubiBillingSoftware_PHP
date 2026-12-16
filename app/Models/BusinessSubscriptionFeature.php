<?php

namespace App\Models;

use App\Casts\UtcDateTime;
use App\Models\Concerns\PreventsMutation;
use App\Models\Concerns\UsesUtcTimestamps;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class BusinessSubscriptionFeature extends Model
{
    use PreventsMutation;
    use UsesUtcTimestamps;

    public const UPDATED_AT = null;

    protected $table = 'business_subscription_features';

    protected $fillable = [
        'business_subscription_id',
        'feature_key',
        'is_enabled',
        'created_at',
    ];

    protected function casts(): array
    {
        return [
            'is_enabled' => 'boolean',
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
