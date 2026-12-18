<?php

namespace App\Services\Subscription\Gateway;

class GatewayWebhookEvent
{
    /**
     * @param  array<string, mixed>  $rawPayload
     */
    public function __construct(
        public readonly string $provider,
        public readonly string $status,
        public readonly ?string $externalOrderId,
        public readonly ?string $externalTransactionId,
        public readonly ?string $paymentId,
        public readonly ?int $amountPaise,
        public readonly ?string $currency,
        public readonly ?string $failureClassification = null,
        public readonly ?string $failureReason = null,
        public readonly array $rawPayload = [],
        public readonly ?string $gatewayEventId = null,
        public readonly ?string $eventIdSource = null,
        public readonly ?string $eventType = null,
        public readonly ?string $merchantId = null,
    ) {}

    public const STATUS_VERIFIED = 'VERIFIED';

    public const STATUS_FAILED = 'FAILED';

    public const STATUS_PENDING = 'PENDING';
}
