<?php

namespace App\Models;

use App\Casts\UtcDateTime;
use App\Models\Concerns\PreventsMutation;
use App\Models\Concerns\UsesUtcTimestamps;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

class SubscriptionAuditLog extends Model
{
    use PreventsMutation;
    use UsesUtcTimestamps;

    public const UPDATED_AT = null;

    public const ACTOR_OWNER = 'OWNER';

    public const ACTOR_STAFF = 'STAFF';

    public const ACTOR_SUPERUSER = 'SUPERUSER';

    public const ACTOR_SYSTEM = 'SYSTEM';

    public const ACTOR_GATEWAY = 'GATEWAY';

    protected $table = 'subscription_audit_logs';

    protected $fillable = [
        'event_uuid',
        'business_id',
        'business_subscription_id',
        'related_subscription_id',
        'payment_id',
        'event_type',
        'actor_type',
        'actor_id',
        'reason',
        'previous_state',
        'new_state',
        'ip_address',
        'created_at',
    ];

    protected function casts(): array
    {
        return [
            'previous_state' => 'array',
            'new_state' => 'array',
            'created_at' => UtcDateTime::class,
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (self $model): void {
            if (empty($model->event_uuid)) {
                $model->event_uuid = (string) Str::uuid();
            }
            if ($model->created_at === null) {
                $model->created_at = CarbonImmutable::now('UTC');
            }
        });
    }

    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class, 'business_id', 'id');
    }

    public function subscription(): BelongsTo
    {
        return $this->belongsTo(BusinessSubscription::class, 'business_subscription_id', 'id');
    }

    public function relatedSubscription(): BelongsTo
    {
        return $this->belongsTo(BusinessSubscription::class, 'related_subscription_id', 'id');
    }

    public function payment(): BelongsTo
    {
        return $this->belongsTo(SubscriptionPayment::class, 'payment_id', 'id');
    }
}
