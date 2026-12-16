<?php

namespace App\Services\Subscription\Gateway;

class GatewayOrderResult
{
    /**
     * @param  array<string, mixed>  $checkoutPayload
     * @param  array<string, mixed>  $rawResponse
     */
    public function __construct(
        public readonly bool $succeeded,
        public readonly ?string $externalOrderId = null,
        public readonly ?string $externalTransactionId = null,
        public readonly array $checkoutPayload = [],
        public readonly ?string $failureClassification = null,
        public readonly ?string $errorCode = null,
        public readonly ?string $errorMessage = null,
        public readonly bool $isAmbiguous = false,
        public readonly array $rawResponse = [],
    ) {}
}
