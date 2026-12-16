<?php

namespace App\Services\Subscription\Gateway;

use App\Exceptions\SubscriptionException;
use App\Models\PaymentGatewayConfig;
use App\Models\SubscriptionPayment;
use App\Models\SubscriptionPaymentAttempt;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Paytm adapter explicitly held in non-integration-ready state for new checkouts
 * until official PaytmChecksum SDK and sandbox verification are completed.
 */
class PaytmGatewayAdapter implements PaymentGatewayInterface
{
    public function provider(): string
    {
        return PaymentGatewayConfig::PROVIDER_PAYTM;
    }

    public function isConfigured(): bool
    {
        $cfg = (array) config('subscription.gateways.paytm', []);

        return trim((string) ($cfg['merchant_id'] ?? '')) !== ''
            && trim((string) ($cfg['merchant_key'] ?? '')) !== '';
    }

    public function isIntegrationReady(): bool
    {
        return false;
    }

    public function readinessReason(): ?string
    {
        return 'Paytm official PaytmChecksum SDK signature generation/verification and staging sandbox verification are not yet completed.';
    }

    public function createOrder(
        SubscriptionPayment $payment,
        string $gatewayIdempotencyKey,
        array $context = [],
    ): GatewayOrderResult {
        return new GatewayOrderResult(
            succeeded: false,
            failureClassification: SubscriptionPaymentAttempt::FAILURE_NOT_CONFIGURED,
            errorCode: 'PAYTM_INTEGRATION_NOT_READY',
            errorMessage: $this->readinessReason() ?? 'Paytm is not integration-ready.',
            isAmbiguous: false,
        );
    }

    public function fetchTransactionStatus(
        SubscriptionPayment $payment,
        SubscriptionPaymentAttempt $attempt,
    ): GatewayStatusResult {
        $cfg = (array) config('subscription.gateways.paytm', []);
        $mid = trim((string) ($cfg['merchant_id'] ?? ''));
        $merchantKey = trim((string) ($cfg['merchant_key'] ?? ''));

        if ($mid === '' || $merchantKey === '' || $attempt->external_order_id === null) {
            return new GatewayStatusResult(
                outcome: GatewayStatusResult::OUTCOME_PENDING_UNKNOWN,
                externalOrderId: $attempt->external_order_id,
                errorCode: 'PAYTM_RECONCILE_UNAVAILABLE',
                errorMessage: 'Paytm reconciliation requires merchant credentials and order ID.',
            );
        }

        if (! $this->isIntegrationReady()) {
            return new GatewayStatusResult(
                outcome: GatewayStatusResult::OUTCOME_PENDING_UNKNOWN,
                externalOrderId: $attempt->external_order_id,
                errorCode: 'PAYTM_INTEGRATION_NOT_READY',
                errorMessage: $this->readinessReason() ?? 'Paytm integration is not verified for status polling.',
            );
        }

        $baseUrl = rtrim((string) ($cfg['base_url'] ?? 'https://securegw-stage.paytm.in'), '/');
        $timeout = max(1, (int) ($cfg['timeout_seconds'] ?? 10));

        try {
            $response = Http::timeout($timeout)->post("{$baseUrl}/v3/order/status", [
                'body' => ['mid' => $mid, 'orderId' => $attempt->external_order_id],
            ]);
        } catch (Throwable $e) {
            return new GatewayStatusResult(
                outcome: GatewayStatusResult::OUTCOME_PENDING_UNKNOWN,
                externalOrderId: $attempt->external_order_id,
                errorCode: 'PAYTM_STATUS_UNREACHABLE',
                errorMessage: 'Unable to confirm Paytm transaction status.',
            );
        }

        $json = $response->json();

        return new GatewayStatusResult(
            outcome: GatewayStatusResult::OUTCOME_PENDING_UNKNOWN,
            externalOrderId: $attempt->external_order_id,
            errorCode: 'PAYTM_STATUS_PENDING',
            rawResponse: is_array($json) ? $json : [],
        );
    }

    public function verifyWebhookSignature(string $rawBody, array $headers): bool
    {
        if (! $this->isIntegrationReady()) {
            return false;
        }

        $cfg = (array) config('subscription.gateways.paytm', []);
        $secret = trim((string) ($cfg['webhook_secret'] ?? ''));
        if ($secret === '') {
            return false;
        }

        $signature = $this->extractHeader($headers, 'x-paytm-signature');
        if ($signature === null || $signature === '') {
            return false;
        }

        $expected = hash_hmac('sha256', $rawBody, $secret);

        return hash_equals($expected, $signature);
    }

    public function parseWebhookPayload(array $payload): GatewayWebhookEvent
    {
        $body = is_array($payload['body'] ?? null) ? $payload['body'] : $payload;
        $rawStatus = strtoupper((string) ($body['status'] ?? $body['STATUS'] ?? ''));

        $normalizedStatus = match (true) {
            in_array($rawStatus, ['TXN_SUCCESS', 'SUCCESS', 'CAPTURED', 'PAID'], true) => GatewayWebhookEvent::STATUS_VERIFIED,
            in_array($rawStatus, ['TXN_FAILURE', 'FAILED', 'FAILURE', 'CANCELLED'], true) => GatewayWebhookEvent::STATUS_FAILED,
            default => GatewayWebhookEvent::STATUS_PENDING,
        };

        // Note: `amount_paise` is an internal/custom compatibility field expressed directly in
        // integer minor units (paise), whereas Paytm's standard provider fields `txnAmount` /
        // `TXNAMOUNT` are expressed in major currency units (rupees/INR).
        $customAmountPaise = isset($body['amount_paise']) && is_numeric($body['amount_paise'])
            ? (int) $body['amount_paise']
            : null;

        $lowerStandardPaise = isset($body['txnAmount']) && is_numeric($body['txnAmount'])
            ? (int) round(((float) $body['txnAmount']) * 100)
            : null;
        $upperStandardPaise = isset($body['TXNAMOUNT']) && is_numeric($body['TXNAMOUNT'])
            ? (int) round(((float) $body['TXNAMOUNT']) * 100)
            : null;

        if ($lowerStandardPaise !== null && $upperStandardPaise !== null && $lowerStandardPaise !== $upperStandardPaise) {
            throw new SubscriptionException(
                'Webhook Paytm txnAmount and TXNAMOUNT values conflict.',
                'WEBHOOK_AMOUNT_MISMATCH',
                422
            );
        }

        $standardAmountPaise = $lowerStandardPaise ?? $upperStandardPaise;
        if ($customAmountPaise !== null && $standardAmountPaise !== null && $customAmountPaise !== $standardAmountPaise) {
            throw new SubscriptionException(
                'Webhook custom amount_paise conflicts with standard Paytm txnAmount/TXNAMOUNT.',
                'WEBHOOK_AMOUNT_MISMATCH',
                422
            );
        }

        $amountPaise = $standardAmountPaise ?? $customAmountPaise;

        $rawCurrency = $body['currency'] ?? $body['CURRENCY'] ?? null;
        $currency = is_string($rawCurrency) && trim($rawCurrency) !== ''
            ? strtoupper(trim($rawCurrency))
            : null;

        $resultCode = (string) ($body['resultCode'] ?? $body['RESPCODE'] ?? '');
        $isDecline = in_array($resultCode, ['227', '401', '402', '810'], true);

        return new GatewayWebhookEvent(
            provider: $this->provider(),
            status: $normalizedStatus,
            externalOrderId: isset($body['orderId']) ? (string) $body['orderId'] : (isset($body['ORDERID']) ? (string) $body['ORDERID'] : null),
            externalTransactionId: isset($body['txnId']) ? (string) $body['txnId'] : (isset($body['TXNID']) ? (string) $body['TXNID'] : null),
            paymentId: isset($body['subscription_payment_id']) ? (string) $body['subscription_payment_id'] : null,
            amountPaise: $amountPaise,
            currency: $currency,
            failureClassification: $normalizedStatus === GatewayWebhookEvent::STATUS_FAILED
                ? ($isDecline ? SubscriptionPaymentAttempt::FAILURE_CUSTOMER_DECLINED : SubscriptionPaymentAttempt::FAILURE_GATEWAY_TECHNICAL_ERROR)
                : null,
            failureReason: isset($body['resultMsg']) ? (string) $body['resultMsg'] : (isset($body['RESPMSG']) ? (string) $body['RESPMSG'] : null),
            rawPayload: $payload,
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
