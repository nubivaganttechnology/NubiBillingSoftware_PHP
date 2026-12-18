<?php

namespace App\Services\Subscription\Gateway;

use App\Exceptions\SubscriptionException;
use App\Models\GatewayWebhookEvent as GatewayWebhookEventRecord;
use App\Models\PaymentGatewayConfig;
use App\Models\SubscriptionPayment;
use App\Models\SubscriptionPaymentAttempt;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Throwable;

class RazorpayGatewayAdapter implements PaymentGatewayInterface
{
    public function provider(): string
    {
        return PaymentGatewayConfig::PROVIDER_RAZORPAY;
    }

    public function isConfigured(): bool
    {
        $cfg = (array) config('subscription.gateways.razorpay', []);

        return trim((string) ($cfg['key_id'] ?? '')) !== ''
            && trim((string) ($cfg['key_secret'] ?? '')) !== ''
            && trim((string) ($cfg['webhook_secret'] ?? '')) !== '';
    }

    public function isIntegrationReady(): bool
    {
        return $this->isConfigured();
    }

    public function readinessReason(): ?string
    {
        if (! $this->isConfigured()) {
            return 'Razorpay API key_id, key_secret, and webhook_secret must be configured.';
        }

        return null;
    }

    public function createOrder(
        SubscriptionPayment $payment,
        string $gatewayIdempotencyKey,
        array $context = [],
    ): GatewayOrderResult {
        $cfg = (array) config('subscription.gateways.razorpay', []);
        $keyId = trim((string) ($cfg['key_id'] ?? ''));
        $keySecret = trim((string) ($cfg['key_secret'] ?? ''));

        if ($keyId === '' || $keySecret === '') {
            return new GatewayOrderResult(
                succeeded: false,
                failureClassification: SubscriptionPaymentAttempt::FAILURE_NOT_CONFIGURED,
                errorCode: 'RAZORPAY_NOT_CONFIGURED',
                errorMessage: 'Razorpay API credentials are not configured on the server.',
            );
        }

        $baseUrl = rtrim((string) ($cfg['base_url'] ?? 'https://api.razorpay.com/v1'), '/');
        $timeout = max(1, (int) ($cfg['timeout_seconds'] ?? 10));
        $receipt = 'nb_rzp_'.substr(str_replace('-', '', (string) $payment->id), 0, 24);

        $payload = [
            'amount' => (int) $payment->amount_paise,
            'currency' => (string) $payment->currency,
            'receipt' => $receipt,
            'notes' => [
                'subscription_payment_id' => (string) $payment->id,
                'business_id' => (string) $payment->business_id,
                'gateway_idempotency_key' => $gatewayIdempotencyKey,
            ],
        ];

        try {
            $response = Http::timeout($timeout)
                ->withBasicAuth($keyId, $keySecret)
                ->withHeaders([
                    'X-Idempotency-Key' => $gatewayIdempotencyKey,
                    'Accept' => 'application/json',
                ])
                ->post("{$baseUrl}/orders", $payload);
        } catch (ConnectionException $e) {
            return new GatewayOrderResult(
                succeeded: false,
                failureClassification: SubscriptionPaymentAttempt::FAILURE_GATEWAY_TIMEOUT,
                errorCode: 'RAZORPAY_TIMEOUT',
                errorMessage: 'Razorpay request timed out; status verification is required.',
                isAmbiguous: true,
                rawResponse: ['exception' => 'ConnectionException'],
            );
        } catch (Throwable $e) {
            return new GatewayOrderResult(
                succeeded: false,
                failureClassification: SubscriptionPaymentAttempt::FAILURE_GATEWAY_OUTAGE,
                errorCode: 'RAZORPAY_TRANSPORT_ERROR',
                errorMessage: 'Razorpay gateway transport failed.',
                rawResponse: ['exception' => $e::class],
            );
        }

        $json = $response->json();
        $json = is_array($json) ? $json : [];

        if ($response->serverError()) {
            return new GatewayOrderResult(
                succeeded: false,
                failureClassification: SubscriptionPaymentAttempt::FAILURE_GATEWAY_OUTAGE,
                errorCode: 'RAZORPAY_HTTP_'.$response->status(),
                errorMessage: 'Razorpay gateway is temporarily unavailable.',
                rawResponse: $json,
            );
        }

        $orderId = (string) ($json['id'] ?? '');
        if ($response->successful() && $orderId !== '') {
            return new GatewayOrderResult(
                succeeded: true,
                externalOrderId: $orderId,
                checkoutPayload: [
                    'gateway' => $this->provider(),
                    'order_id' => $orderId,
                    'key_id' => $keyId,
                    'amount_paise' => (int) $payment->amount_paise,
                    'currency' => (string) $payment->currency,
                    'receipt' => $receipt,
                ],
                rawResponse: $json,
            );
        }

        $error = is_array($json['error'] ?? null) ? $json['error'] : [];
        $errorCode = (string) ($error['code'] ?? 'RAZORPAY_HTTP_'.$response->status());
        $isDecline = strtoupper($errorCode) === 'BAD_REQUEST_ERROR'
            && str_contains(strtolower((string) ($error['description'] ?? '')), 'declined');

        return new GatewayOrderResult(
            succeeded: false,
            failureClassification: $isDecline
                ? SubscriptionPaymentAttempt::FAILURE_CUSTOMER_DECLINED
                : SubscriptionPaymentAttempt::FAILURE_GATEWAY_TECHNICAL_ERROR,
            errorCode: $errorCode,
            errorMessage: (string) ($error['description'] ?? 'Razorpay failed to create order.'),
            rawResponse: $json,
        );
    }

    public function fetchTransactionStatus(
        SubscriptionPayment $payment,
        SubscriptionPaymentAttempt $attempt,
    ): GatewayStatusResult {
        $cfg = (array) config('subscription.gateways.razorpay', []);
        $keyId = trim((string) ($cfg['key_id'] ?? ''));
        $keySecret = trim((string) ($cfg['key_secret'] ?? ''));

        if ($keyId === '' || $keySecret === '' || $attempt->external_order_id === null) {
            return new GatewayStatusResult(
                outcome: GatewayStatusResult::OUTCOME_PENDING_UNKNOWN,
                externalOrderId: $attempt->external_order_id,
                errorCode: 'RAZORPAY_RECONCILE_UNAVAILABLE',
                errorMessage: 'Razorpay credentials or external order ID missing for reconciliation.',
            );
        }

        $baseUrl = rtrim((string) ($cfg['base_url'] ?? 'https://api.razorpay.com/v1'), '/');
        $timeout = max(1, (int) ($cfg['timeout_seconds'] ?? 10));

        try {
            $response = Http::timeout($timeout)
                ->withBasicAuth($keyId, $keySecret)
                ->get("{$baseUrl}/orders/{$attempt->external_order_id}/payments");
        } catch (Throwable $e) {
            return new GatewayStatusResult(
                outcome: GatewayStatusResult::OUTCOME_PENDING_UNKNOWN,
                externalOrderId: $attempt->external_order_id,
                errorCode: 'RAZORPAY_STATUS_UNREACHABLE',
                errorMessage: 'Unable to reach Razorpay for order payment reconciliation.',
            );
        }

        $json = $response->json();
        if (! $response->successful() || ! is_array($json) || ! array_key_exists('items', $json) || ! is_array($json['items'])) {
            return new GatewayStatusResult(
                outcome: GatewayStatusResult::OUTCOME_PENDING_UNKNOWN,
                externalOrderId: $attempt->external_order_id,
                errorCode: $response->successful() ? 'RAZORPAY_MALFORMED_RESPONSE' : 'RAZORPAY_HTTP_'.$response->status(),
                errorMessage: 'Razorpay order-payments response was invalid or unsuccessful.',
                rawResponse: is_array($json) ? $json : [],
            );
        }

        $capturedItem = null;
        $pendingItem = null;
        $failedItem = null;
        $ownershipMismatch = false;

        foreach ($json['items'] as $item) {
            if (! is_array($item)) {
                continue;
            }
            if (isset($item['order_id']) && (string) $item['order_id'] !== (string) $attempt->external_order_id) {
                continue;
            }

            $itemNotes = is_array($item['notes'] ?? null) ? $item['notes'] : [];
            $notePaymentId = isset($itemNotes['subscription_payment_id'])
                ? trim((string) $itemNotes['subscription_payment_id'])
                : '';
            if ($notePaymentId !== '' && $notePaymentId !== (string) $payment->id) {
                $ownershipMismatch = true;
                continue;
            }

            $status = strtolower((string) ($item['status'] ?? ''));
            if ($status === 'captured') {
                $capturedItem = $item;
                break;
            }
            if (in_array($status, ['authorized', 'created', 'pending'], true)) {
                $pendingItem ??= $item;
            } elseif ($status === 'failed') {
                $failedItem ??= $item;
            }
        }

        if ($capturedItem !== null) {
            $paymentId = trim((string) ($capturedItem['id'] ?? ''));
            if ($paymentId === '') {
                return new GatewayStatusResult(
                    outcome: GatewayStatusResult::OUTCOME_PENDING_UNKNOWN,
                    externalOrderId: $attempt->external_order_id,
                    errorCode: 'RAZORPAY_MALFORMED_PAYMENT_ENTITY',
                    errorMessage: 'Captured Razorpay payment lacked an identifier.',
                    rawResponse: $json,
                );
            }

            $capturedOrderId = isset($capturedItem['order_id']) && trim((string) $capturedItem['order_id']) !== ''
                ? trim((string) $capturedItem['order_id'])
                : null;
            $capturedCurrency = isset($capturedItem['currency']) && is_string($capturedItem['currency']) && trim($capturedItem['currency']) !== ''
                ? strtoupper(trim($capturedItem['currency']))
                : null;

            return new GatewayStatusResult(
                outcome: GatewayStatusResult::OUTCOME_PAID,
                externalOrderId: $capturedOrderId,
                externalTransactionId: $paymentId,
                amountPaise: isset($capturedItem['amount']) && is_numeric($capturedItem['amount']) ? (int) $capturedItem['amount'] : null,
                currency: $capturedCurrency,
                rawResponse: $json,
            );
        }

        if ($pendingItem !== null) {
            return new GatewayStatusResult(
                outcome: GatewayStatusResult::OUTCOME_PENDING_UNKNOWN,
                externalOrderId: $attempt->external_order_id,
                externalTransactionId: isset($pendingItem['id']) ? (string) $pendingItem['id'] : null,
                errorCode: 'RAZORPAY_PAYMENT_'.strtoupper((string) ($pendingItem['status'] ?? 'PENDING')),
                errorMessage: 'Razorpay payment is authorized or created but not yet captured.',
                rawResponse: $json,
            );
        }

        if ($failedItem !== null) {
            $errorCode = (string) ($failedItem['error_code'] ?? 'RAZORPAY_PAYMENT_FAILED');
            $errorReason = strtolower((string) ($failedItem['error_reason'] ?? ''));
            $errorDescription = strtolower((string) ($failedItem['error_description'] ?? ''));
            $errorSource = strtolower((string) ($failedItem['error_source'] ?? ''));

            $isCustomerDecline = $errorSource === 'customer'
                || str_contains($errorReason, 'insufficient')
                || str_contains($errorReason, 'declined')
                || str_contains($errorReason, 'cancelled')
                || str_contains($errorReason, 'authentication')
                || str_contains($errorDescription, 'insufficient')
                || str_contains($errorDescription, 'declined')
                || str_contains($errorDescription, 'cancelled by');

            return new GatewayStatusResult(
                outcome: $isCustomerDecline ? GatewayStatusResult::OUTCOME_CUSTOMER_DECLINED : GatewayStatusResult::OUTCOME_FAILED,
                externalOrderId: (string) ($failedItem['order_id'] ?? $attempt->external_order_id),
                externalTransactionId: isset($failedItem['id']) ? (string) $failedItem['id'] : null,
                failureClassification: $isCustomerDecline
                    ? SubscriptionPaymentAttempt::FAILURE_CUSTOMER_DECLINED
                    : SubscriptionPaymentAttempt::FAILURE_GATEWAY_TECHNICAL_ERROR,
                errorCode: $errorCode,
                errorMessage: (string) ($failedItem['error_description'] ?? $failedItem['error_reason'] ?? 'Razorpay payment failed.'),
                rawResponse: $json,
            );
        }

        if ($ownershipMismatch) {
            return new GatewayStatusResult(
                outcome: GatewayStatusResult::OUTCOME_PENDING_UNKNOWN,
                externalOrderId: $attempt->external_order_id,
                errorCode: 'RAZORPAY_OWNERSHIP_MISMATCH',
                errorMessage: 'Razorpay payment entity belongs to a different subscription payment.',
                rawResponse: $json,
            );
        }

        return new GatewayStatusResult(
            outcome: GatewayStatusResult::OUTCOME_PENDING_UNKNOWN,
            externalOrderId: $attempt->external_order_id,
            errorCode: 'RAZORPAY_NO_PAYMENT_ATTEMPTS',
            errorMessage: 'No Razorpay payment entity exists yet for this order.',
            rawResponse: $json,
        );
    }

    public function verifyWebhookSignature(string $rawBody, array $headers): bool
    {
        $cfg = (array) config('subscription.gateways.razorpay', []);
        $secret = trim((string) ($cfg['webhook_secret'] ?? ''));
        if ($secret === '') {
            return false;
        }

        $signature = $this->extractHeader($headers, 'x-razorpay-signature');
        if ($signature === null || $signature === '') {
            return false;
        }

        $expected = hash_hmac('sha256', $rawBody, $secret);

        return hash_equals($expected, $signature);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  array<string, string|array<int, string>|null>  $headers
     */
    public function parseWebhookPayload(array $payload, array $headers = []): GatewayWebhookEvent
    {
        $eventName = strtolower((string) ($payload['event'] ?? ''));
        $paymentEntity = $payload['payload']['payment']['entity'] ?? $payload['payment'] ?? [];
        $orderEntity = $payload['payload']['order']['entity'] ?? $payload['order'] ?? [];

        $paymentEntity = is_array($paymentEntity) ? $paymentEntity : [];
        $orderEntity = is_array($orderEntity) ? $orderEntity : [];

        $entityStatus = strtolower((string) ($paymentEntity['status'] ?? $orderEntity['status'] ?? ''));
        $normalizedStatus = match (true) {
            in_array($eventName, ['payment.captured', 'order.paid'], true)
                || in_array($entityStatus, ['captured', 'paid'], true) => GatewayWebhookEvent::STATUS_VERIFIED,
            $eventName === 'payment.failed' || $entityStatus === 'failed' => GatewayWebhookEvent::STATUS_FAILED,
            default => GatewayWebhookEvent::STATUS_PENDING,
        };

        $paymentNotes = is_array($paymentEntity['notes'] ?? null) ? $paymentEntity['notes'] : [];
        $orderNotes = is_array($orderEntity['notes'] ?? null) ? $orderEntity['notes'] : [];

        $paymentLevelId = isset($paymentNotes['subscription_payment_id'])
            ? trim((string) $paymentNotes['subscription_payment_id'])
            : '';
        $orderLevelId = isset($orderNotes['subscription_payment_id'])
            ? trim((string) $orderNotes['subscription_payment_id'])
            : '';

        if ($paymentLevelId !== '' && $orderLevelId !== '' && $paymentLevelId !== $orderLevelId) {
            throw new SubscriptionException(
                'Webhook payment-level and order-level subscription_payment_id notes conflict.',
                'WEBHOOK_OWNERSHIP_MISMATCH',
                403
            );
        }

        $resolvedPaymentId = $paymentLevelId !== ''
            ? $paymentLevelId
            : ($orderLevelId !== '' ? $orderLevelId : null);

        $errorReason = (string) ($paymentEntity['error_reason'] ?? $paymentEntity['error_description'] ?? '');
        $isDecline = str_contains(strtolower($errorReason), 'insufficient')
            || str_contains(strtolower($errorReason), 'declined')
            || str_contains(strtolower($errorReason), 'cancelled_by_user');

        $rawAmount = $paymentEntity['amount'] ?? $orderEntity['amount'] ?? null;
        $rawCurrency = $paymentEntity['currency'] ?? $orderEntity['currency'] ?? null;
        $currency = is_string($rawCurrency) && trim($rawCurrency) !== ''
            ? strtoupper(trim($rawCurrency))
            : null;

        // Extract genuine Razorpay delivery/event identity without falling back to payment/order IDs.
        $headerEventId = trim((string) ($this->extractHeader($headers, 'x-razorpay-event-id') ?? ''));
        $explicitPayloadEventId = isset($payload['event_id']) && is_string($payload['event_id'])
            ? trim($payload['event_id'])
            : '';
        if ($explicitPayloadEventId === ''
            && (($payload['entity'] ?? null) === 'event' || str_starts_with((string) ($payload['id'] ?? ''), 'evt_'))) {
            $explicitPayloadEventId = trim((string) ($payload['id'] ?? ''));
        }

        $gatewayEventId = $headerEventId !== ''
            ? $headerEventId
            : ($explicitPayloadEventId !== '' ? $explicitPayloadEventId : null);
        $eventIdSource = $headerEventId !== ''
            ? GatewayWebhookEventRecord::SOURCE_PROVIDER_HEADER
            : ($explicitPayloadEventId !== '' ? GatewayWebhookEventRecord::SOURCE_PROVIDER_PAYLOAD : null);

        if ($gatewayEventId !== null && strlen($gatewayEventId) > 191) {
            throw new SubscriptionException(
                'Webhook event identifier exceeds supported maximum length.',
                'INVALID_WEBHOOK_EVENT_ID',
                422
            );
        }

        return new GatewayWebhookEvent(
            provider: $this->provider(),
            status: $normalizedStatus,
            externalOrderId: isset($paymentEntity['order_id'])
                ? (string) $paymentEntity['order_id']
                : (isset($orderEntity['id']) ? (string) $orderEntity['id'] : null),
            externalTransactionId: isset($paymentEntity['id']) ? (string) $paymentEntity['id'] : null,
            paymentId: $resolvedPaymentId,
            amountPaise: is_numeric($rawAmount) ? (int) $rawAmount : null,
            currency: $currency,
            failureClassification: $normalizedStatus === GatewayWebhookEvent::STATUS_FAILED
                ? ($isDecline ? SubscriptionPaymentAttempt::FAILURE_CUSTOMER_DECLINED : SubscriptionPaymentAttempt::FAILURE_GATEWAY_TECHNICAL_ERROR)
                : null,
            failureReason: $errorReason !== '' ? $errorReason : null,
            rawPayload: $payload,
            gatewayEventId: $gatewayEventId,
            eventIdSource: $eventIdSource,
            eventType: $eventName !== '' ? $eventName : $normalizedStatus,
        );
    }

    /**
     * @param  array<string, string|array<int, string>|null>  $headers
     */
    private function extractHeader(array $headers, string $needle): ?string
    {
        foreach ($headers as $key => $value) {
            if (strtolower((string) $key) === strtolower($needle)) {
                return is_array($value) ? (isset($value[0]) ? (string) $value[0] : null) : ($value !== null ? (string) $value : null);
            }
        }

        return null;
    }
}
