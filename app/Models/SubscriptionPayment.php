<?php

namespace App\Models;

use App\Casts\UtcDateTime;
use App\Exceptions\SubscriptionException;
use App\Models\Concerns\UsesUtcTimestamps;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Schema;

class SubscriptionPayment extends Model
{
    use HasUuids;
    use UsesUtcTimestamps;

    public const TYPE_PUBLIC_PURCHASE = 'PUBLIC_PURCHASE';

    public const TYPE_PRIVATE_MANUAL = 'PRIVATE_MANUAL';

    public const TYPE_ENTERPRISE_PERPETUAL = 'ENTERPRISE_PERPETUAL';

    public const TYPE_ADJUSTMENT = 'ADJUSTMENT';

    public const STATUS_INITIATED = 'INITIATED';

    public const STATUS_VERIFIED = 'VERIFIED';

    public const STATUS_FAILED = 'FAILED';

    public const STATUS_REFUND_REQUESTED = 'REFUND_REQUESTED';

    public const STATUS_REFUND_PROCESSING = 'REFUND_PROCESSING';

    public const STATUS_REFUND_FAILED = 'REFUND_FAILED';

    public const STATUS_REFUNDED = 'REFUNDED';

    public const STATUS_CANCELLED = 'CANCELLED';

    public const GATEWAY_PAYTM = 'PAYTM';

    public const GATEWAY_RAZORPAY = 'RAZORPAY';

    public const GATEWAY_SUPERUSER_MANUAL = 'SUPERUSER_MANUAL';

    /**
     * Statuses in which an external verified payment reference remains reserved.
     *
     * @var list<string>
     */
    public const VERIFIED_REFERENCE_ACTIVE_STATUSES = [
        self::STATUS_VERIFIED,
        self::STATUS_REFUND_REQUESTED,
        self::STATUS_REFUND_PROCESSING,
        self::STATUS_REFUNDED,
    ];

    /**
     * Statuses in which an external refund reference remains reserved.
     *
     * @var list<string>
     */
    public const REFUND_REFERENCE_ACTIVE_STATUSES = [
        self::STATUS_REFUND_PROCESSING,
        self::STATUS_REFUNDED,
    ];

    protected $table = 'subscription_payments';

    protected $keyType = 'string';

    public $incrementing = false;

    protected $fillable = [
        'business_id',
        'plan_id',
        'business_subscription_id',
        'payment_type',
        'amount_paise',
        'currency',
        'gateway_provider',
        'payment_reference',
        'idempotency_key',
        'status',
        'failure_reason',
        'verified_by',
        'verified_at',
        'paid_at',
        'refunded_at',
        'refund_reference',
        'metadata',
    ];

    protected function casts(): array
    {
        return [
            'plan_id' => 'integer',
            'amount_paise' => 'integer',
            'verified_at' => UtcDateTime::class,
            'paid_at' => UtcDateTime::class,
            'refunded_at' => UtcDateTime::class,
            'metadata' => 'array',
            'created_at' => UtcDateTime::class,
            'updated_at' => UtcDateTime::class,
        ];
    }

    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class, 'business_id', 'id');
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(Plan::class, 'plan_id', 'id');
    }

    public function subscription(): BelongsTo
    {
        return $this->belongsTo(BusinessSubscription::class, 'business_subscription_id', 'id');
    }

    public function events(): HasMany
    {
        return $this->hasMany(SubscriptionPaymentEvent::class, 'payment_id', 'id')->orderBy('id');
    }

    public function attempts(): HasMany
    {
        return $this->hasMany(SubscriptionPaymentAttempt::class, 'subscription_payment_id', 'id')->orderBy('attempt_number');
    }

    public function auditLogs(): HasMany
    {
        return $this->hasMany(SubscriptionAuditLog::class, 'payment_id', 'id')->orderBy('id');
    }

    protected static function booted(): void
    {
        static::saving(function (self $payment): void {
            $payment->syncReferenceSlots();
        });
    }

    public function syncReferenceSlots(): static
    {
        $schema = Schema::connection($this->getConnectionName());
        if (! $schema->hasColumns($this->getTable(), ['verified_reference_slot', 'refund_reference_slot'])) {
            return $this;
        }

        $status = strtoupper(trim((string) ($this->status ?? '')));
        $this->verified_reference_slot = self::buildVerifiedReferenceSlot(
            $this->gateway_provider,
            $this->payment_reference,
            $status,
        );
        $this->refund_reference_slot = self::buildRefundReferenceSlot(
            $this->gateway_provider,
            $this->refund_reference,
            $status,
        );

        return $this;
    }

    public static function buildVerifiedReferenceSlot(
        ?string $gatewayProvider,
        ?string $paymentReference,
        string $status,
    ): ?string {
        $normalizedStatus = strtoupper(trim($status));
        if (! in_array($normalizedStatus, self::VERIFIED_REFERENCE_ACTIVE_STATUSES, true)) {
            return null;
        }

        $normalizedRef = trim((string) ($paymentReference ?? ''));
        if ($normalizedRef === '' || strtoupper($normalizedRef) === 'RECONCILED_PAID') {
            return null;
        }

        return self::encodeCanonicalSlot($gatewayProvider, $normalizedRef);
    }

    public static function buildRefundReferenceSlot(
        ?string $gatewayProvider,
        ?string $refundReference,
        string $status,
    ): ?string {
        $normalizedStatus = strtoupper(trim($status));
        if (! in_array($normalizedStatus, self::REFUND_REFERENCE_ACTIVE_STATUSES, true)) {
            return null;
        }

        $normalizedRef = trim((string) ($refundReference ?? ''));
        if ($normalizedRef === '') {
            return null;
        }

        return self::encodeCanonicalSlot($gatewayProvider, $normalizedRef);
    }

    public static function mapUniqueConstraintException(QueryException $exception): ?SubscriptionException
    {
        $sqlState = (string) ($exception->errorInfo[0] ?? $exception->getCode());
        $driverCode = (int) ($exception->errorInfo[1] ?? 0);
        if (! in_array($sqlState, ['23000', '23505'], true) && ! in_array($driverCode, [1062, 19, 2067], true)) {
            return null;
        }

        // Prefer the raw PDO driver error message (errorInfo[2]) so column names inside
        // Laravel's appended "(SQL: insert into ...)" diagnostic never cause false matches.
        $driverMessage = (string) ($exception->errorInfo[2] ?? '');
        if ($driverMessage === '') {
            $driverMessage = (string) preg_replace('/\((?:Connection|SQL):.*$/s', '', $exception->getMessage());
        }
        $normalizedMessage = strtolower($driverMessage);

        if (str_contains($normalizedMessage, 'sp_verified_ref_slot_unique') || str_contains($normalizedMessage, 'verified_reference_slot')) {
            return new SubscriptionException(
                'Payment reference has already been used for another verified payment.',
                'DUPLICATE_PAYMENT_REFERENCE',
                409
            );
        }

        if (str_contains($normalizedMessage, 'sp_refund_ref_slot_unique') || str_contains($normalizedMessage, 'refund_reference_slot')) {
            return new SubscriptionException(
                'Refund reference has already been claimed by another payment.',
                'DUPLICATE_REFUND_REFERENCE',
                409
            );
        }

        return null;
    }

    private static function encodeCanonicalSlot(?string $gatewayProvider, string $normalizedReference): string
    {
        $normalizedProvider = strtoupper(trim((string) ($gatewayProvider ?? '')));
        $raw = rawurlencode($normalizedProvider).':'.$normalizedReference;

        if (strlen($raw) > 255) {
            return 'H256:'.hash('sha256', $raw);
        }

        return $raw;
    }
}
