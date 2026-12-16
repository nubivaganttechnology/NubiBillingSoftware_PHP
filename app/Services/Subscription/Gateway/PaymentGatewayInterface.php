<?php

namespace App\Services\Subscription\Gateway;

use App\Models\SubscriptionPayment;
use App\Models\SubscriptionPaymentAttempt;

interface PaymentGatewayInterface
{
    public function provider(): string;

    public function isConfigured(): bool;

    public function isIntegrationReady(): bool;

    public function readinessReason(): ?string;

    /**
     * Create a gateway order / checkout session using a gateway-specific idempotency key.
     *
     * @param  array<string, mixed>  $context
     */
    public function createOrder(
        SubscriptionPayment $payment,
        string $gatewayIdempotencyKey,
        array $context = [],
    ): GatewayOrderResult;

    /**
     * Query the authoritative transaction status from the gateway for reconciliation.
     */
    public function fetchTransactionStatus(
        SubscriptionPayment $payment,
        SubscriptionPaymentAttempt $attempt,
    ): GatewayStatusResult;

    /**
     * Verify incoming webhook signature in constant time. Fail closed when secret is missing or invalid.
     *
     * @param  array<string, string|array<int, string>|null>  $headers
     */
    public function verifyWebhookSignature(string $rawBody, array $headers): bool;

    /**
     * Parse verified webhook payload into normalized event structure.
     *
     * @param  array<string, mixed>  $payload
     */
    public function parseWebhookPayload(array $payload): GatewayWebhookEvent;
}
