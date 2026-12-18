<?php

namespace App\Services\Subscription\Gateway;

use App\Exceptions\SubscriptionException;
use App\Models\PaymentGatewayConfig;
use App\Models\SubscriptionPayment;
use App\Models\SubscriptionPaymentAttempt;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use paytm\paytmchecksum\PaytmChecksum;
use Throwable;

/**
 * Paytm Payment Gateway adapter following the official Paytm Initiate Transaction (v1),
 * Transaction Status (v3), and CHECKSUMHASH callback/webhook contracts.
 *
 * Remains non-integration-ready (`isIntegrationReady() === false`) until merchant
 * credentials, endpoints, the official `paytm/paytmchecksum` SDK, and explicit
 * sandbox verification (`subscription.gateways.paytm.sandbox_verified`) are satisfied.
 */
class PaytmGatewayAdapter implements PaymentGatewayInterface
{
    public function provider(): string
    {
        return PaymentGatewayConfig::PROVIDER_PAYTM;
    }

    public function hasOfficialSdk(): bool
    {
        return class_exists(PaytmChecksum::class)
            && method_exists(PaytmChecksum::class, 'generateSignature')
            && method_exists(PaytmChecksum::class, 'verifySignature');
    }

    public function isConfigured(): bool
    {
        $cfg = $this->resolveRuntimeConfig();

        return $cfg['merchant_id'] !== ''
            && $cfg['merchant_key'] !== ''
            && $cfg['website'] !== ''
            && $this->isValidHttpUrl($cfg['callback_url'])
            && $this->isValidHttpsUrl($cfg['base_url'])
            && in_array($cfg['mode'], [PaymentGatewayConfig::MODE_SANDBOX, PaymentGatewayConfig::MODE_PRODUCTION], true);
    }

    public function isIntegrationReady(): bool
    {
        $cfg = $this->resolveRuntimeConfig();

        return $this->isConfigured()
            && $this->hasOfficialSdk()
            && $cfg['sandbox_verified'] === true;
    }

    public function readinessReason(): ?string
    {
        if ($this->isIntegrationReady()) {
            return null;
        }

        $cfg = $this->resolveRuntimeConfig();
        $missing = [];

        if ($cfg['merchant_id'] === '' || $cfg['merchant_key'] === '' || $cfg['website'] === '') {
            $missing[] = 'Paytm merchant_id, merchant_key, and website';
        }
        if (! $this->isValidHttpUrl($cfg['callback_url'])) {
            $missing[] = 'valid Paytm callback_url';
        }
        if (! $this->isValidHttpsUrl($cfg['base_url'])) {
            $missing[] = 'valid HTTPS Paytm environment base URL';
        }
        if (! $this->hasOfficialSdk()) {
            $missing[] = 'official paytm/paytmchecksum PaytmChecksum SDK';
        }
        if ($cfg['sandbox_verified'] !== true) {
            $missing[] = 'PaytmChecksum staging sandbox verification';
        }

        return 'Paytm is not integration-ready: missing '.implode(', ', $missing).'.';
    }

    public function createOrder(
        SubscriptionPayment $payment,
        string $gatewayIdempotencyKey,
        array $context = [],
    ): GatewayOrderResult {
        if (! $this->isIntegrationReady()) {
            return new GatewayOrderResult(
                succeeded: false,
                failureClassification: SubscriptionPaymentAttempt::FAILURE_NOT_CONFIGURED,
                errorCode: 'PAYTM_INTEGRATION_NOT_READY',
                errorMessage: $this->readinessReason() ?? 'Paytm is not integration-ready.',
                isAmbiguous: false,
            );
        }

        $cfg = $this->resolveRuntimeConfig();
        $mid = $cfg['merchant_id'];
        $merchantKey = $cfg['merchant_key'];
        $website = $cfg['website'];
        $channelId = $cfg['channel_id'];
        $baseUrl = $cfg['base_url'];
        $timeout = $cfg['timeout_seconds'];

        $callbackOverride = isset($context['callback_url']) ? trim((string) $context['callback_url']) : '';
        $callbackUrl = $callbackOverride !== '' ? $callbackOverride : $cfg['callback_url'];
        if (! $this->isValidHttpUrl($callbackUrl)) {
            return new GatewayOrderResult(
                succeeded: false,
                failureClassification: SubscriptionPaymentAttempt::FAILURE_NOT_CONFIGURED,
                errorCode: 'PAYTM_INVALID_CALLBACK_URL',
                errorMessage: 'Paytm callback URL must be a valid HTTP or HTTPS URL.',
                isAmbiguous: false,
            );
        }

        $currency = strtoupper(trim((string) $payment->currency));
        $amountPaise = (int) $payment->amount_paise;
        if ($amountPaise <= 0 || $currency === '') {
            return new GatewayOrderResult(
                succeeded: false,
                failureClassification: SubscriptionPaymentAttempt::FAILURE_GATEWAY_TECHNICAL_ERROR,
                errorCode: 'PAYTM_INVALID_PAYMENT_AMOUNT',
                errorMessage: 'Payment amount and currency must be valid before initiating Paytm transaction.',
                isAmbiguous: false,
            );
        }

        $attemptNumber = max(1, (int) ($context['attempt_number'] ?? 1));
        $orderId = $this->buildOrderId((string) $payment->id, $attemptNumber);
        $formattedAmount = $this->formatPaiseToDecimal($amountPaise);
        $customerId = $this->sanitizeCustomerId((string) ($context['customer_id'] ?? $payment->business_id));

        $bodyParams = [
            'requestType' => 'Payment',
            'mid' => $mid,
            'websiteName' => $website,
            'orderId' => $orderId,
            'callbackUrl' => $callbackUrl,
            'txnAmount' => [
                'value' => $formattedAmount,
                'currency' => $currency,
            ],
            'userInfo' => [
                'custId' => $customerId,
            ],
        ];

        $bodyJson = json_encode($bodyParams, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $signature = $this->generateJsonSignature($bodyJson, $merchantKey);
        if ($signature === null) {
            return new GatewayOrderResult(
                succeeded: false,
                failureClassification: SubscriptionPaymentAttempt::FAILURE_GATEWAY_TECHNICAL_ERROR,
                errorCode: 'PAYTM_SIGNATURE_GENERATION_FAILED',
                errorMessage: 'Unable to sign Paytm initiateTransaction request.',
                isAmbiguous: false,
            );
        }

        $headJson = json_encode([
            'channelId' => $channelId,
            'signature' => $signature,
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $wirePayload = '{"head":'.$headJson.',"body":'.$bodyJson.'}';

        $endpoint = "{$baseUrl}/theia/api/v1/initiateTransaction?mid=".rawurlencode($mid).'&orderId='.rawurlencode($orderId);

        try {
            $response = Http::timeout($timeout)
                ->withHeaders(['Accept' => 'application/json'])
                ->withBody($wirePayload, 'application/json')
                ->post($endpoint);
        } catch (ConnectionException) {
            return new GatewayOrderResult(
                succeeded: false,
                externalOrderId: $orderId,
                failureClassification: SubscriptionPaymentAttempt::FAILURE_GATEWAY_TIMEOUT,
                errorCode: 'PAYTM_TIMEOUT',
                errorMessage: 'Paytm initiateTransaction request timed out; status verification is required.',
                isAmbiguous: true,
                rawResponse: ['exception' => 'ConnectionException'],
            );
        } catch (Throwable $e) {
            return new GatewayOrderResult(
                succeeded: false,
                externalOrderId: $orderId,
                failureClassification: SubscriptionPaymentAttempt::FAILURE_GATEWAY_OUTAGE,
                errorCode: 'PAYTM_TRANSPORT_ERROR',
                errorMessage: 'Paytm gateway transport failed.',
                isAmbiguous: false,
                rawResponse: ['exception' => $e::class],
            );
        }

        $rawResponseBody = (string) $response->body();
        $json = $response->json();
        $json = is_array($json) ? $json : [];

        if ($response->serverError()) {
            return new GatewayOrderResult(
                succeeded: false,
                externalOrderId: $orderId,
                failureClassification: SubscriptionPaymentAttempt::FAILURE_GATEWAY_OUTAGE,
                errorCode: 'PAYTM_HTTP_'.$response->status(),
                errorMessage: 'Paytm gateway is temporarily unavailable.',
                isAmbiguous: false,
                rawResponse: $json,
            );
        }

        if (! $response->successful()) {
            $respBody = is_array($json['body'] ?? null) ? $json['body'] : [];
            $resultInfo = is_array($respBody['resultInfo'] ?? null) ? $respBody['resultInfo'] : [];
            $resultCode = (string) ($resultInfo['resultCode'] ?? 'PAYTM_HTTP_'.$response->status());
            $resultMsg = (string) ($resultInfo['resultMsg'] ?? 'Paytm failed to initiate transaction.');
            $isDecline = $this->isCustomerDecline($resultCode, $resultMsg);

            return new GatewayOrderResult(
                succeeded: false,
                externalOrderId: $orderId,
                failureClassification: $isDecline
                    ? SubscriptionPaymentAttempt::FAILURE_CUSTOMER_DECLINED
                    : SubscriptionPaymentAttempt::FAILURE_GATEWAY_TECHNICAL_ERROR,
                errorCode: $resultCode,
                errorMessage: $resultMsg,
                isAmbiguous: false,
                rawResponse: $json,
            );
        }

        if (! $this->verifyEnvelopeSignature($rawResponseBody, $json, $merchantKey)) {
            return new GatewayOrderResult(
                succeeded: false,
                externalOrderId: $orderId,
                failureClassification: SubscriptionPaymentAttempt::FAILURE_SIGNATURE_INVALID,
                errorCode: 'PAYTM_INVALID_RESPONSE_SIGNATURE',
                errorMessage: 'Paytm initiateTransaction response signature verification failed.',
                isAmbiguous: false,
                rawResponse: $json,
            );
        }

        $respBody = is_array($json['body'] ?? null) ? $json['body'] : [];
        $returnedMid = isset($respBody['mid']) ? trim((string) $respBody['mid']) : '';
        $returnedOrderId = isset($respBody['orderId']) ? trim((string) $respBody['orderId']) : '';

        if (($returnedMid !== '' && ! hash_equals($mid, $returnedMid))
            || ($returnedOrderId !== '' && $returnedOrderId !== $orderId)) {
            return new GatewayOrderResult(
                succeeded: false,
                externalOrderId: $orderId,
                failureClassification: SubscriptionPaymentAttempt::FAILURE_OWNERSHIP_MISMATCH,
                errorCode: 'PAYTM_RESPONSE_IDENTITY_MISMATCH',
                errorMessage: 'Paytm initiateTransaction response MID or orderId mismatched.',
                isAmbiguous: false,
                rawResponse: $json,
            );
        }

        $resultInfo = is_array($respBody['resultInfo'] ?? null) ? $respBody['resultInfo'] : [];
        $resultStatus = strtoupper(trim((string) ($resultInfo['resultStatus'] ?? '')));
        $resultCode = trim((string) ($resultInfo['resultCode'] ?? ''));
        $resultMsg = trim((string) ($resultInfo['resultMsg'] ?? ''));
        $txnToken = trim((string) ($respBody['txnToken'] ?? ''));

        if ($resultStatus === 'S' && $txnToken !== '') {
            return new GatewayOrderResult(
                succeeded: true,
                externalOrderId: $orderId,
                checkoutPayload: [
                    'gateway' => $this->provider(),
                    'mode' => $cfg['mode'],
                    'mid' => $mid,
                    'order_id' => $orderId,
                    'txn_token' => $txnToken,
                    'txn_amount' => $formattedAmount,
                    'amount_paise' => $amountPaise,
                    'currency' => $currency,
                    'website' => $website,
                    'callback_url' => $callbackUrl,
                    'base_url' => $baseUrl,
                ],
                rawResponse: $json,
            );
        }

        if ($resultStatus === 'F') {
            $isDecline = $this->isCustomerDecline($resultCode, $resultMsg);

            return new GatewayOrderResult(
                succeeded: false,
                externalOrderId: $orderId,
                failureClassification: $isDecline
                    ? SubscriptionPaymentAttempt::FAILURE_CUSTOMER_DECLINED
                    : SubscriptionPaymentAttempt::FAILURE_GATEWAY_TECHNICAL_ERROR,
                errorCode: $resultCode !== '' ? $resultCode : 'PAYTM_INITIATE_FAILED',
                errorMessage: $resultMsg !== '' ? $resultMsg : 'Paytm rejected transaction initiation.',
                isAmbiguous: false,
                rawResponse: $json,
            );
        }

        return new GatewayOrderResult(
            succeeded: false,
            externalOrderId: $orderId,
            failureClassification: SubscriptionPaymentAttempt::FAILURE_AMBIGUOUS_OUTCOME,
            errorCode: $resultCode !== '' ? $resultCode : 'PAYTM_AMBIGUOUS_INITIATE_RESPONSE',
            errorMessage: $resultMsg !== '' ? $resultMsg : 'Paytm initiateTransaction returned an unconfirmed response.',
            isAmbiguous: true,
            rawResponse: $json,
        );
    }

    public function fetchTransactionStatus(
        SubscriptionPayment $payment,
        SubscriptionPaymentAttempt $attempt,
    ): GatewayStatusResult {
        $cfg = $this->resolveRuntimeConfig();
        $mid = $cfg['merchant_id'];
        $merchantKey = $cfg['merchant_key'];
        $expectedOrderId = trim((string) ($attempt->external_order_id ?? ''));

        if (! $this->isConfigured() || $expectedOrderId === '') {
            return new GatewayStatusResult(
                outcome: GatewayStatusResult::OUTCOME_PENDING_UNKNOWN,
                externalOrderId: $attempt->external_order_id,
                errorCode: 'PAYTM_RECONCILE_UNAVAILABLE',
                errorMessage: 'Paytm reconciliation requires valid configuration and order ID.',
            );
        }

        if (! $this->hasOfficialSdk() || ! $this->isIntegrationReady()) {
            return new GatewayStatusResult(
                outcome: GatewayStatusResult::OUTCOME_PENDING_UNKNOWN,
                externalOrderId: $expectedOrderId,
                errorCode: 'PAYTM_INTEGRATION_NOT_READY',
                errorMessage: $this->readinessReason() ?? 'Paytm integration is not verified for status polling.',
            );
        }

        $bodyParams = [
            'mid' => $mid,
            'orderId' => $expectedOrderId,
        ];
        $bodyJson = json_encode($bodyParams, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $signature = $this->generateJsonSignature($bodyJson, $merchantKey);
        if ($signature === null) {
            return new GatewayStatusResult(
                outcome: GatewayStatusResult::OUTCOME_PENDING_UNKNOWN,
                externalOrderId: $expectedOrderId,
                errorCode: 'PAYTM_STATUS_SIGNING_FAILED',
                errorMessage: 'Unable to sign Paytm order status request.',
            );
        }

        $headJson = json_encode(['signature' => $signature], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $wirePayload = '{"head":'.$headJson.',"body":'.$bodyJson.'}';

        try {
            $response = Http::timeout($cfg['timeout_seconds'])
                ->withHeaders(['Accept' => 'application/json'])
                ->withBody($wirePayload, 'application/json')
                ->post("{$cfg['base_url']}/v3/order/status");
        } catch (Throwable) {
            return new GatewayStatusResult(
                outcome: GatewayStatusResult::OUTCOME_PENDING_UNKNOWN,
                externalOrderId: $expectedOrderId,
                errorCode: 'PAYTM_STATUS_UNREACHABLE',
                errorMessage: 'Unable to confirm Paytm transaction status.',
            );
        }

        if (! $response->successful()) {
            $rawError = $response->json();

            return new GatewayStatusResult(
                outcome: GatewayStatusResult::OUTCOME_PENDING_UNKNOWN,
                externalOrderId: $expectedOrderId,
                errorCode: 'PAYTM_STATUS_HTTP_'.$response->status(),
                errorMessage: 'Paytm transaction status request did not succeed.',
                rawResponse: is_array($rawError) ? $rawError : [],
            );
        }

        $rawResponseBody = (string) $response->body();
        $json = $response->json();
        if (! is_array($json)) {
            return new GatewayStatusResult(
                outcome: GatewayStatusResult::OUTCOME_PENDING_UNKNOWN,
                externalOrderId: $expectedOrderId,
                errorCode: 'PAYTM_STATUS_MALFORMED',
                errorMessage: 'Paytm returned non-JSON status payload.',
            );
        }

        if (! $this->verifyEnvelopeSignature($rawResponseBody, $json, $merchantKey)) {
            return new GatewayStatusResult(
                outcome: GatewayStatusResult::OUTCOME_PENDING_UNKNOWN,
                externalOrderId: $expectedOrderId,
                errorCode: 'PAYTM_INVALID_STATUS_SIGNATURE',
                errorMessage: 'Paytm order status response signature verification failed.',
                rawResponse: $json,
            );
        }

        $body = is_array($json['body'] ?? null) ? $json['body'] : [];
        $resultInfo = is_array($body['resultInfo'] ?? null) ? $body['resultInfo'] : [];
        $resultStatus = strtoupper(trim((string) ($resultInfo['resultStatus'] ?? '')));
        $resultCode = trim((string) ($resultInfo['resultCode'] ?? ''));
        $resultMsg = trim((string) ($resultInfo['resultMsg'] ?? ''));

        $reportedMid = trim((string) ($body['mid'] ?? $body['MID'] ?? ''));
        $reportedOrderId = trim((string) ($body['orderId'] ?? $body['ORDERID'] ?? ''));

        if ($reportedMid !== '' && ! hash_equals($mid, $reportedMid)) {
            return new GatewayStatusResult(
                outcome: GatewayStatusResult::OUTCOME_PENDING_UNKNOWN,
                externalOrderId: $expectedOrderId,
                errorCode: 'PAYTM_MID_MISMATCH',
                errorMessage: 'Paytm status response merchant ID does not match configured merchant.',
                rawResponse: $json,
            );
        }

        if ($reportedOrderId !== '' && $reportedOrderId !== $expectedOrderId) {
            return new GatewayStatusResult(
                outcome: GatewayStatusResult::OUTCOME_PENDING_UNKNOWN,
                externalOrderId: $expectedOrderId,
                errorCode: 'PAYTM_ORDER_MISMATCH',
                errorMessage: 'Paytm status response order ID does not match expected attempt order ID.',
                rawResponse: $json,
            );
        }

        if ($resultStatus === 'TXN_SUCCESS') {
            if ($reportedMid === '' || $reportedOrderId === '') {
                return new GatewayStatusResult(
                    outcome: GatewayStatusResult::OUTCOME_PENDING_UNKNOWN,
                    externalOrderId: $expectedOrderId,
                    errorCode: 'PAYTM_STATUS_IDENTITY_MISSING',
                    errorMessage: 'Paytm paid status response must explicitly include mid and orderId.',
                    rawResponse: $json,
                );
            }

            $txnId = trim((string) ($body['txnId'] ?? $body['TXNID'] ?? ''));
            if ($txnId === '') {
                return new GatewayStatusResult(
                    outcome: GatewayStatusResult::OUTCOME_PENDING_UNKNOWN,
                    externalOrderId: $expectedOrderId,
                    errorCode: 'PAYTM_TXN_ID_MISSING',
                    errorMessage: 'Paytm paid status response must include txnId.',
                    rawResponse: $json,
                );
            }

            $amountPaise = $this->parseMajorAmountToPaise($body['txnAmount'] ?? $body['TXNAMOUNT'] ?? null);
            if ($amountPaise === null || $amountPaise !== (int) $payment->amount_paise) {
                return new GatewayStatusResult(
                    outcome: GatewayStatusResult::OUTCOME_PENDING_UNKNOWN,
                    externalOrderId: $expectedOrderId,
                    externalTransactionId: $txnId,
                    errorCode: 'PAYTM_AMOUNT_MISMATCH',
                    errorMessage: 'Paytm status amount is missing, invalid, or mismatches expected payment amount.',
                    rawResponse: $json,
                );
            }

            $rawCurrency = $body['currency'] ?? $body['CURRENCY'] ?? null;
            $currency = is_string($rawCurrency) && trim($rawCurrency) !== ''
                ? strtoupper(trim($rawCurrency))
                : null;

            return new GatewayStatusResult(
                outcome: GatewayStatusResult::OUTCOME_PAID,
                externalOrderId: $reportedOrderId,
                externalTransactionId: $txnId,
                amountPaise: $amountPaise,
                currency: $currency,
                rawResponse: $json,
            );
        }

        if ($resultStatus === 'TXN_FAILURE') {
            $isDecline = $this->isCustomerDecline($resultCode, $resultMsg);

            return new GatewayStatusResult(
                outcome: $isDecline
                    ? GatewayStatusResult::OUTCOME_CUSTOMER_DECLINED
                    : GatewayStatusResult::OUTCOME_FAILED,
                externalOrderId: $expectedOrderId,
                externalTransactionId: isset($body['txnId']) ? trim((string) $body['txnId']) : null,
                failureClassification: $isDecline
                    ? SubscriptionPaymentAttempt::FAILURE_CUSTOMER_DECLINED
                    : SubscriptionPaymentAttempt::FAILURE_GATEWAY_TECHNICAL_ERROR,
                errorCode: $resultCode !== '' ? $resultCode : 'PAYTM_TXN_FAILURE',
                errorMessage: $resultMsg !== '' ? $resultMsg : 'Paytm reported transaction failure.',
                rawResponse: $json,
            );
        }

        if ($resultStatus === 'PENDING') {
            return new GatewayStatusResult(
                outcome: GatewayStatusResult::OUTCOME_PENDING_UNKNOWN,
                externalOrderId: $expectedOrderId,
                errorCode: $resultCode !== '' ? $resultCode : 'PAYTM_STATUS_PENDING',
                errorMessage: $resultMsg !== '' ? $resultMsg : 'Paytm transaction is still pending.',
                rawResponse: $json,
            );
        }

        return new GatewayStatusResult(
            outcome: GatewayStatusResult::OUTCOME_PENDING_UNKNOWN,
            externalOrderId: $expectedOrderId,
            errorCode: 'PAYTM_STATUS_UNKNOWN',
            errorMessage: 'Paytm returned an unrecognized or missing transaction status.',
            rawResponse: $json,
        );
    }

    public function verifyWebhookSignature(string $rawBody, array $headers): bool
    {
        if (! $this->isIntegrationReady() || trim($rawBody) === '') {
            return false;
        }

        $cfg = $this->resolveRuntimeConfig();
        $merchantKey = $cfg['merchant_key'];
        if ($merchantKey === '') {
            return false;
        }

        $contentType = strtolower(trim((string) ($this->extractHeader($headers, 'content-type') ?? '')));

        if ($this->isFormUrlEncodedContentType($contentType)) {
            $params = $this->parseStrictFormUrlEncoded($rawBody);
            if ($params === null) {
                return false;
            }

            return $this->verifyFlatParamsChecksum($params, $merchantKey);
        }

        if ($contentType !== '' && ! $this->isJsonContentType($contentType)) {
            return false;
        }

        $decoded = json_decode($rawBody, true);
        if (! is_array($decoded)) {
            return false;
        }

        if (isset($decoded['head']) && is_array($decoded['head']) && isset($decoded['body']) && is_array($decoded['body'])) {
            return $this->verifyEnvelopeSignature($rawBody, $decoded, $merchantKey);
        }

        return $this->verifyFlatParamsChecksum($decoded, $merchantKey);
    }

    /**
     * Decode verified Paytm webhook raw payload supporting both `application/json`
     * and `application/x-www-form-urlencoded` without allowing mixed/ambiguous bodies.
     *
     * @param  array<string, string|array<int, string>|null>  $headers
     * @return array<string, mixed>|null
     */
    public function decodeWebhookPayload(string $rawBody, array $headers = []): ?array
    {
        $contentType = strtolower(trim((string) ($this->extractHeader($headers, 'content-type') ?? '')));

        if ($this->isFormUrlEncodedContentType($contentType)) {
            return $this->parseStrictFormUrlEncoded($rawBody);
        }

        if ($contentType !== '' && ! $this->isJsonContentType($contentType)) {
            return null;
        }

        $decoded = json_decode($rawBody, true);

        return is_array($decoded) ? $decoded : null;
    }

    /**
     * Standard Paytm S2S payment webhooks transmit order/transaction parameters
     * (`ORDERID`, `TXNID`, `STATUS`, `RESPCODE`, `CHECKSUMHASH`) without an
     * officially documented webhook delivery/event ID header or payload field
     * (`head.requestId` belongs to ancillary/tokenization API request envelopes,
     * not webhook event delivery identity).
     *
     * Returning `null` for `gatewayEventId` delegates deduplication to
     * `SubscriptionGatewayOrchestrator`'s canonical full-payload SHA-256
     * fallback (`PAYLOAD_SHA256_FALLBACK`). Limitation: byte/key-equivalent
     * retries deduplicate at the webhook-inbox layer, whereas retries whose
     * payload fields differ generate distinct fallback hashes and fall through
     * to payment-level idempotency, conflict, and reference-slot checks.
     *
     * @param  array<string, mixed>  $payload
     * @param  array<string, string|array<int, string>|null>  $headers
     */
    public function parseWebhookPayload(array $payload, array $headers = []): GatewayWebhookEvent
    {
        $body = is_array($payload['body'] ?? null) ? $payload['body'] : $payload;
        $resultInfo = is_array($body['resultInfo'] ?? null) ? $body['resultInfo'] : [];

        $reportedMid = trim((string) ($body['MID'] ?? $body['mid'] ?? ''));

        $rawStatus = strtoupper(trim((string) ($body['STATUS'] ?? $body['status'] ?? ($resultInfo['resultStatus'] ?? ''))));
        if ($rawStatus === '') {
            throw new SubscriptionException(
                'Paytm webhook payload is missing transaction status.',
                'WEBHOOK_MALFORMED_PAYLOAD',
                422
            );
        }

        $normalizedStatus = match (true) {
            in_array($rawStatus, ['TXN_SUCCESS', 'SUCCESS', 'CAPTURED', 'PAID'], true) => GatewayWebhookEvent::STATUS_VERIFIED,
            in_array($rawStatus, ['TXN_FAILURE', 'FAILED', 'FAILURE', 'CANCELLED'], true) => GatewayWebhookEvent::STATUS_FAILED,
            default => GatewayWebhookEvent::STATUS_PENDING,
        };

        // Note: `amount_paise` is an internal/custom compatibility field expressed directly in
        // integer minor units (paise), whereas Paytm's standard provider fields `txnAmount` /
        // `TXNAMOUNT` are expressed in major currency units (rupees/INR).
        $customAmountPaise = null;
        if (array_key_exists('amount_paise', $body) && $body['amount_paise'] !== null && $body['amount_paise'] !== '') {
            if (! is_int($body['amount_paise']) && ! (is_string($body['amount_paise']) && preg_match('/^\d+$/', trim($body['amount_paise'])) === 1)) {
                throw new SubscriptionException(
                    'Webhook Paytm amount_paise must be a non-negative integer.',
                    'WEBHOOK_AMOUNT_MISMATCH',
                    422
                );
            }
            $customAmountPaise = (int) $body['amount_paise'];
        }

        $lowerStandardPaise = $this->parseWebhookMajorAmountIfPresent($body, 'txnAmount');
        $upperStandardPaise = $this->parseWebhookMajorAmountIfPresent($body, 'TXNAMOUNT');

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

        $rawCurrency = $body['CURRENCY'] ?? $body['currency'] ?? null;
        $currency = is_string($rawCurrency) && trim($rawCurrency) !== ''
            ? strtoupper(trim($rawCurrency))
            : null;

        $externalOrderId = trim((string) ($body['ORDERID'] ?? $body['orderId'] ?? ''));
        $externalTxnId = trim((string) ($body['TXNID'] ?? $body['txnId'] ?? ''));

        $rawPaymentId = $body['subscription_payment_id']
            ?? $body['MERC_UNQ_REF']
            ?? $body['mercUnqRef']
            ?? $body['UDF_1']
            ?? null;
        $paymentId = is_string($rawPaymentId) && trim($rawPaymentId) !== '' ? trim($rawPaymentId) : null;

        $resultCode = trim((string) ($body['RESPCODE'] ?? $body['resultCode'] ?? ($resultInfo['resultCode'] ?? '')));
        $resultMsg = trim((string) ($body['RESPMSG'] ?? $body['resultMsg'] ?? ($resultInfo['resultMsg'] ?? '')));
        $isDecline = $this->isCustomerDecline($resultCode, $resultMsg);

        return new GatewayWebhookEvent(
            provider: $this->provider(),
            status: $normalizedStatus,
            externalOrderId: $externalOrderId !== '' ? $externalOrderId : null,
            externalTransactionId: $externalTxnId !== '' ? $externalTxnId : null,
            paymentId: $paymentId,
            amountPaise: $amountPaise,
            currency: $currency,
            failureClassification: $normalizedStatus === GatewayWebhookEvent::STATUS_FAILED
                ? ($isDecline ? SubscriptionPaymentAttempt::FAILURE_CUSTOMER_DECLINED : SubscriptionPaymentAttempt::FAILURE_GATEWAY_TECHNICAL_ERROR)
                : null,
            failureReason: $resultMsg !== '' ? $resultMsg : null,
            rawPayload: $payload,
            gatewayEventId: null,
            eventIdSource: null,
            eventType: $rawStatus,
            merchantId: $reportedMid !== '' ? $reportedMid : null,
        );
    }

    /**
     * @return array{
     *     mode: string,
     *     merchant_id: string,
     *     merchant_key: string,
     *     website: string,
     *     channel_id: string,
     *     callback_url: string,
     *     base_url: string,
     *     timeout_seconds: int,
     *     sandbox_verified: bool
     * }
     */
    private function resolveRuntimeConfig(): array
    {
        $cfg = (array) config('subscription.gateways.paytm', []);
        $configMode = strtoupper(trim((string) ($cfg['mode'] ?? PaymentGatewayConfig::MODE_SANDBOX)));
        $mode = $configMode;

        try {
            if (Schema::hasTable('payment_gateway_configs')) {
                $dbMode = PaymentGatewayConfig::query()
                    ->where('provider', PaymentGatewayConfig::PROVIDER_PAYTM)
                    ->value('mode');
                if (is_string($dbMode) && trim($dbMode) !== '') {
                    $mode = strtoupper(trim($dbMode));
                }
            }
        } catch (Throwable) {
            // Fall back cleanly to static config mode when DB is unavailable.
        }

        $sandboxUrl = rtrim(trim((string) ($cfg['sandbox_base_url'] ?? '')), '/');
        $productionUrl = rtrim(trim((string) ($cfg['production_base_url'] ?? '')), '/');
        $fallbackBaseUrl = rtrim(trim((string) ($cfg['base_url'] ?? '')), '/');

        $baseUrl = $mode === PaymentGatewayConfig::MODE_PRODUCTION
            ? ($productionUrl !== '' ? $productionUrl : $fallbackBaseUrl)
            : ($sandboxUrl !== '' ? $sandboxUrl : $fallbackBaseUrl);

        $channelId = strtoupper(trim((string) ($cfg['channel_id'] ?? 'WEB')));

        return [
            'mode' => $mode,
            'merchant_id' => trim((string) ($cfg['merchant_id'] ?? '')),
            'merchant_key' => trim((string) ($cfg['merchant_key'] ?? '')),
            'website' => trim((string) ($cfg['website'] ?? '')),
            'channel_id' => $channelId !== '' ? $channelId : 'WEB',
            'callback_url' => trim((string) ($cfg['callback_url'] ?? '')),
            'base_url' => $baseUrl,
            'timeout_seconds' => max(1, (int) ($cfg['timeout_seconds'] ?? 10)),
            'sandbox_verified' => (bool) ($cfg['sandbox_verified'] ?? false),
        ];
    }

    private function buildOrderId(string $paymentId, int $attemptNumber): string
    {
        $compactId = strtoupper(str_replace('-', '', trim($paymentId)));

        return substr("NB_{$compactId}_A{$attemptNumber}", 0, 50);
    }

    private function formatPaiseToDecimal(int $amountPaise): string
    {
        $whole = intdiv($amountPaise, 100);
        $fraction = str_pad((string) ($amountPaise % 100), 2, '0', STR_PAD_LEFT);

        return "{$whole}.{$fraction}";
    }

    private function sanitizeCustomerId(string $raw): string
    {
        $clean = preg_replace('/[^A-Za-z0-9_@.-]/', '_', trim($raw)) ?? '';

        return substr($clean !== '' ? $clean : 'CUSTOMER', 0, 64);
    }

    private function parseWebhookMajorAmountIfPresent(array $body, string $key): ?int
    {
        if (! array_key_exists($key, $body) || $body[$key] === null || trim((string) $body[$key]) === '') {
            return null;
        }

        $parsed = $this->parseMajorAmountToPaise($body[$key]);
        if ($parsed === null) {
            throw new SubscriptionException(
                "Webhook Paytm {$key} amount is invalid.",
                'WEBHOOK_AMOUNT_MISMATCH',
                422
            );
        }

        return $parsed;
    }

    private function parseMajorAmountToPaise(mixed $rawAmount): ?int
    {
        if (is_array($rawAmount) || is_object($rawAmount) || $rawAmount === null) {
            return null;
        }

        $value = trim((string) $rawAmount);
        if ($value === '' || preg_match('/^(\d+)(?:\.(\d{1,2}))?$/', $value, $matches) !== 1) {
            return null;
        }

        $whole = (int) $matches[1];
        $fraction = isset($matches[2]) ? str_pad($matches[2], 2, '0', STR_PAD_RIGHT) : '00';

        return ($whole * 100) + (int) $fraction;
    }

    private function generateJsonSignature(string $bodyJson, string $merchantKey): ?string
    {
        if (! $this->hasOfficialSdk() || $merchantKey === '') {
            return null;
        }

        try {
            $signature = PaytmChecksum::generateSignature($bodyJson, $merchantKey);

            return is_string($signature) && trim($signature) !== '' ? trim($signature) : null;
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * @param  array<string, mixed>  $decoded
     */
    private function verifyEnvelopeSignature(string $rawPayload, array $decoded, string $merchantKey): bool
    {
        if (! $this->hasOfficialSdk() || $merchantKey === '') {
            return false;
        }

        $head = is_array($decoded['head'] ?? null) ? $decoded['head'] : null;
        $body = is_array($decoded['body'] ?? null) ? $decoded['body'] : null;
        $signature = is_array($head) && is_string($head['signature'] ?? null) ? trim($head['signature']) : '';
        if ($head === null || $body === null || $signature === '') {
            return false;
        }

        $candidates = [];
        $rawBodySlice = $this->extractRawJsonProperty($rawPayload, 'body');
        if ($rawBodySlice !== null) {
            $candidates[] = $rawBodySlice;
        }
        $candidates[] = json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $candidates[] = json_encode($body);

        foreach ($candidates as $candidate) {
            if (! is_string($candidate) || $candidate === '') {
                continue;
            }
            try {
                if (PaytmChecksum::verifySignature($candidate, $merchantKey, $signature) === true) {
                    return true;
                }
            } catch (Throwable) {
                continue;
            }
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $params
     */
    private function verifyFlatParamsChecksum(array $params, string $merchantKey): bool
    {
        if (! $this->hasOfficialSdk() || $merchantKey === '' || $params === []) {
            return false;
        }

        $checksum = $params['CHECKSUMHASH'] ?? null;
        if (! is_string($checksum) || trim($checksum) === '') {
            return false;
        }
        $checksum = trim($checksum);

        $sanitized = [];
        foreach ($params as $key => $value) {
            $keyStr = (string) $key;
            if (strtoupper($keyStr) === 'CHECKSUMHASH') {
                continue;
            }
            if (is_array($value) || is_object($value)) {
                return false;
            }
            $sanitized[$keyStr] = $value;
        }

        try {
            return PaytmChecksum::verifySignature($sanitized, $merchantKey, $checksum) === true;
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * Strict query-string parser rejecting nested arrays (`k[]=v`), malformed segments,
     * and duplicate keys (preventing HTTP parameter pollution on CHECKSUMHASH payloads).
     *
     * @return array<string, string>|null
     */
    private function parseStrictFormUrlEncoded(string $rawBody): ?array
    {
        $trimmed = trim($rawBody);
        if ($trimmed === '') {
            return null;
        }

        $result = [];
        foreach (explode('&', $trimmed) as $pair) {
            if ($pair === '' || ! str_contains($pair, '=')) {
                return null;
            }
            [$rawKey, $rawValue] = explode('=', $pair, 2);
            $key = urldecode($rawKey);
            $value = urldecode($rawValue);
            if ($key === '' || str_contains($key, '[') || str_contains($key, ']') || array_key_exists($key, $result)) {
                return null;
            }
            $result[$key] = $value;
        }

        return $result !== [] ? $result : null;
    }

    /**
     * Extract verbatim top-level JSON object substring for `"property": { ... }` when present.
     */
    private function extractRawJsonProperty(string $rawJson, string $property): ?string
    {
        $pattern = '/"'.preg_quote($property, '/').'"\s*:\s*\{/';
        if (preg_match($pattern, $rawJson, $match, PREG_OFFSET_CAPTURE) !== 1) {
            return null;
        }

        $openBracePos = strpos($rawJson, '{', (int) $match[0][1]);
        if ($openBracePos === false) {
            return null;
        }

        $length = strlen($rawJson);
        $depth = 0;
        $inString = false;
        $escaped = false;

        for ($i = $openBracePos; $i < $length; $i++) {
            $ch = $rawJson[$i];
            if ($inString) {
                if ($escaped) {
                    $escaped = false;
                } elseif ($ch === '\\') {
                    $escaped = true;
                } elseif ($ch === '"') {
                    $inString = false;
                }

                continue;
            }

            if ($ch === '"') {
                $inString = true;
            } elseif ($ch === '{') {
                $depth++;
            } elseif ($ch === '}') {
                $depth--;
                if ($depth === 0) {
                    return substr($rawJson, $openBracePos, $i - $openBracePos + 1);
                }
            }
        }

        return null;
    }

    private function isCustomerDecline(string $resultCode, string $resultMsg): bool
    {
        if (in_array(trim($resultCode), ['227', '401', '402', '810', '141', '196', '235'], true)) {
            return true;
        }

        $msg = strtolower($resultMsg);

        return str_contains($msg, 'insufficient')
            || str_contains($msg, 'declined')
            || str_contains($msg, 'cancelled by user')
            || str_contains($msg, 'canceled by user')
            || str_contains($msg, 'user dropped');
    }

    private function isValidHttpUrl(string $url): bool
    {
        if ($url === '' || filter_var($url, FILTER_VALIDATE_URL) === false) {
            return false;
        }

        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
        $host = (string) parse_url($url, PHP_URL_HOST);

        return in_array($scheme, ['http', 'https'], true) && $host !== '';
    }

    private function isValidHttpsUrl(string $url): bool
    {
        if ($url === '' || filter_var($url, FILTER_VALIDATE_URL) === false) {
            return false;
        }

        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
        $host = (string) parse_url($url, PHP_URL_HOST);

        return $scheme === 'https' && $host !== '';
    }

    private function isFormUrlEncodedContentType(string $contentType): bool
    {
        return str_contains($contentType, 'application/x-www-form-urlencoded');
    }

    private function isJsonContentType(string $contentType): bool
    {
        return str_contains($contentType, 'application/json') || str_contains($contentType, '+json');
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
