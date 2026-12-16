<?php

namespace App\Models;

use App\Casts\UtcDateTime;
use App\Models\Concerns\UsesUtcTimestamps;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SubscriptionPaymentAttempt extends Model
{
    use HasUuids;
    use UsesUtcTimestamps;

    public const STATUS_INITIATED = 'INITIATED';

    public const STATUS_RECONCILING = 'RECONCILING';

    public const STATUS_TIMED_OUT = 'TIMED_OUT';

    public const STATUS_TECHNICAL_FAILURE = 'TECHNICAL_FAILURE';

    public const STATUS_CUSTOMER_DECLINED = 'CUSTOMER_DECLINED';

    public const STATUS_VERIFIED = 'VERIFIED';

    public const STATUS_CANCELLED = 'CANCELLED';

    public const FAILURE_CUSTOMER_DECLINED = 'CUSTOMER_DECLINED';

    public const FAILURE_GATEWAY_OUTAGE = 'GATEWAY_OUTAGE';

    public const FAILURE_GATEWAY_TIMEOUT = 'GATEWAY_TIMEOUT';

    public const FAILURE_GATEWAY_TECHNICAL_ERROR = 'GATEWAY_TECHNICAL_ERROR';

    public const FAILURE_AMBIGUOUS_OUTCOME = 'AMBIGUOUS_OUTCOME';

    public const FAILURE_SIGNATURE_INVALID = 'SIGNATURE_INVALID';

    public const FAILURE_OWNERSHIP_MISMATCH = 'OWNERSHIP_MISMATCH';

    public const FAILURE_NOT_CONFIGURED = 'NOT_CONFIGURED';

    protected $table = 'subscription_payment_attempts';

    protected $keyType = 'string';

    public $incrementing = false;

    protected $fillable = [
        'subscription_payment_id',
        'business_id',
        'attempt_number',
        'gateway_provider',
        'attempt_status',
        'gateway_idempotency_key',
        'external_order_id',
        'external_transaction_id',
        'failure_classification',
        'error_code',
        'error_message',
        'is_ambiguous',
        'reconciled_at',
        'fallback_from_attempt_id',
        'gateway_response_payload',
    ];

    protected function casts(): array
    {
        return [
            'attempt_number' => 'integer',
            'is_ambiguous' => 'boolean',
            'reconciled_at' => UtcDateTime::class,
            'gateway_response_payload' => 'array',
            'created_at' => UtcDateTime::class,
            'updated_at' => UtcDateTime::class,
        ];
    }

    public function payment(): BelongsTo
    {
        return $this->belongsTo(SubscriptionPayment::class, 'subscription_payment_id', 'id');
    }

    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class, 'business_id', 'id');
    }
}
