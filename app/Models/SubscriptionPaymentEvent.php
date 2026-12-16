<?php

namespace App\Models;

use App\Casts\UtcDateTime;
use App\Models\Concerns\PreventsMutation;
use App\Models\Concerns\UsesUtcTimestamps;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

class SubscriptionPaymentEvent extends Model
{
    use PreventsMutation;
    use UsesUtcTimestamps;

    public const UPDATED_AT = null;

    protected $table = 'subscription_payment_events';

    protected $fillable = [
        'event_uuid',
        'payment_id',
        'business_id',
        'from_status',
        'to_status',
        'actor_type',
        'actor_id',
        'external_reference',
        'reason',
        'payload',
        'occurred_at',
        'created_at',
    ];

    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'occurred_at' => UtcDateTime::class,
            'created_at' => UtcDateTime::class,
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (self $model): void {
            if (empty($model->event_uuid)) {
                $model->event_uuid = (string) Str::uuid();
            }
            if ($model->occurred_at === null) {
                $model->occurred_at = CarbonImmutable::now('UTC');
            }
            if ($model->created_at === null) {
                $model->created_at = CarbonImmutable::now('UTC');
            }
        });
    }

    public function payment(): BelongsTo
    {
        return $this->belongsTo(SubscriptionPayment::class, 'payment_id', 'id');
    }

    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class, 'business_id', 'id');
    }
}
