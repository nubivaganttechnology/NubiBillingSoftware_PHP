<?php

namespace App\Services\Subscription\Gateway;

class GatewayStatusResult
{
    /**
     * @param  array<string, mixed>  $rawResponse
     */
    public function __construct(
        public readonly string $outcome,
        public readonly ?string $externalOrderId = null,
        public readonly ?string $externalTransactionId = null,
        public readonly ?int $amountPaise = null,
        public readonly ?string $currency = null,
        public readonly ?string $failureClassification = null,
        public readonly ?string $errorCode = null,
        public readonly ?string $errorMessage = null,
        public readonly array $rawResponse = [],
    ) {}

    public const OUTCOME_PAID = 'PAID';

    public const OUTCOME_FAILED = 'FAILED';

    public const OUTCOME_CUSTOMER_DECLINED = 'CUSTOMER_DECLINED';

    public const OUTCOME_PENDING_UNKNOWN = 'PENDING_UNKNOWN';
}
