<?php

namespace App\Models;

use App\Casts\UtcDateTime;
use App\Models\Concerns\UsesUtcTimestamps;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class GatewayWebhookEvent extends Model
{
    use UsesUtcTimestamps;

    public const STATUS_PROCESSING = 'PROCESSING';

    public const STATUS_COMPLETED = 'COMPLETED';

    public const STATUS_CONFLICT = 'CONFLICT';

    public const STATUS_FAILED = 'FAILED';

    public const SOURCE_PROVIDER_HEADER = 'PROVIDER_HEADER';

    public const SOURCE_PROVIDER_PAYLOAD = 'PROVIDER_PAYLOAD';

    public const SOURCE_PAYLOAD_SHA256_FALLBACK = 'PAYLOAD_SHA256_FALLBACK';

    protected $table = 'gateway_webhook_events';

    protected $fillable = [
        'gateway_provider',
        'gateway_event_id',
        'event_id_source',
        'event_type',
        'external_order_id',
        'external_transaction_id',
        'subscription_payment_id',
        'business_id',
        'payload_sha256',
        'processing_status',
        'http_status',
        'response_code',
        'response_summary',
        'conflict_payload',
        'delivery_count',
        'first_seen_at',
        'last_seen_at',
        'processed_at',
    ];

    protected function casts(): array
    {
        return [
            'http_status' => 'integer',
            'delivery_count' => 'integer',
            'conflict_payload' => 'array',
            'first_seen_at' => UtcDateTime::class,
            'last_seen_at' => UtcDateTime::class,
            'processed_at' => UtcDateTime::class,
            'created_at' => UtcDateTime::class,
            'updated_at' => UtcDateTime::class,
        ];
    }

    public function payment(): BelongsTo
    {
        return $this->belongsTo(SubscriptionPayment::class, 'subscription_payment_id', 'id');
    }
}
