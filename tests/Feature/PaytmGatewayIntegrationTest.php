<?php

namespace Tests\Feature;

use App\Exceptions\SubscriptionException;
use App\Models\Business;
use App\Models\BusinessSubscription;
use App\Models\GatewayWebhookEvent as GatewayWebhookEventRecord;
use App\Models\PaymentGatewayConfig;
use App\Models\Plan;
use App\Models\PlanFeature;
use App\Models\PlanLimit;
use App\Models\SubscriptionPayment;
use App\Models\SubscriptionPaymentAttempt;
use App\Models\User;
use App\Services\Subscription\Gateway\GatewayOrderResult;
use App\Services\Subscription\Gateway\GatewayStatusResult;
use App\Services\Subscription\Gateway\PaytmGatewayAdapter;
use App\Services\Subscription\Gateway\SubscriptionGatewayOrchestrator;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\Request as HttpClientRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use paytm\paytmchecksum\PaytmChecksum;
use Tests\TestCase;

class PaytmGatewayIntegrationTest extends TestCase
{
    private const TEST_MID = 'TEST_PAYTM_MID_01';

    private const TEST_MKEY = 'TestPaytmKey#16B';

    private const TEST_WEBSITE = 'WEBSTAGING';

    private const TEST_CALLBACK = 'https://erp.example.test/api/v1/webhooks/payments/paytm';

    private User $owner;

    private User $superUser;

    private Plan $plan;

    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('users', function (Blueprint $table): void {
            $table->string('id', 100)->primary();
            $table->string('name')->nullable();
            $table->string('email')->unique();
            $table->string('password')->nullable();
            $table->string('role', 32)->default('OWNER');
            $table->string('status', 32)->default('ACTIVE');
            $table->boolean('is_active')->default(true);
            $table->json('payload')->nullable();
            $table->timestamps();
        });

        Schema::create('businesses', function (Blueprint $table): void {
            $table->string('id', 100)->primary();
            $table->string('owner_uid', 100)->nullable();
            $table->string('name')->nullable();
            $table->string('status', 32)->default('ACTIVE');
            $table->tinyInteger('is_deleted')->default(0);
            $table->json('payload')->nullable();
            $table->timestamps();
        });

        Schema::create('audit_logs', function (Blueprint $table): void {
            $table->string('id', 100)->primary();
            $table->string('super_admin_id', 100)->nullable();
            $table->string('module', 100)->nullable();
            $table->string('record_id', 150)->nullable();
            $table->string('action', 100)->nullable();
            $table->json('previous_values')->nullable();
            $table->json('updated_values')->nullable();
            $table->string('status', 32)->nullable();
            $table->boolean('is_deleted')->default(false);
            $table->json('payload')->nullable();
            $table->string('document_path')->nullable();
            $table->string('business_id', 100)->nullable();
            $table->string('outlet_id', 100)->nullable();
            $table->string('tenant_id', 100)->nullable();
            $table->string('product_id', 100)->nullable();
            $table->timestamps();
        });

        (require database_path('migrations/2026_12_10_000001_create_subscription_plans_tables.php'))->up();
        (require database_path('migrations/2026_12_10_000002_create_business_subscriptions_and_snapshots_tables.php'))->up();
        (require database_path('migrations/2026_12_10_000003_create_subscription_overrides_payments_audit_and_licenses_tables.php'))->up();
        (require database_path('migrations/2026_12_10_000004_add_signing_active_slot_and_license_idempotency.php'))->up();
        (require database_path('migrations/2026_12_10_000005_create_subscription_gateway_tables.php'))->up();
        (require database_path('migrations/2026_12_10_000006_add_lifecycle_state_to_business_license_tokens.php'))->up();
        (require database_path('migrations/2026_12_10_000009_add_reference_slots_to_subscription_payments.php'))->up();
        (require database_path('migrations/2026_12_16_000012_create_gateway_webhook_events_table.php'))->up();

        config([
            'subscription.gateways.paytm.enabled' => false,
            'subscription.gateways.paytm.sandbox_verified' => false,
            'subscription.gateways.paytm.mode' => 'SANDBOX',
            'subscription.gateways.paytm.merchant_id' => null,
            'subscription.gateways.paytm.merchant_key' => null,
            'subscription.gateways.paytm.website' => 'WEBSTAGING',
            'subscription.gateways.paytm.channel_id' => 'WEB',
            'subscription.gateways.paytm.callback_url' => null,
            'subscription.gateways.paytm.sandbox_base_url' => 'https://securestage.paytmpayments.com',
            'subscription.gateways.paytm.production_base_url' => 'https://secure.paytmpayments.com',
            'subscription.gateways.paytm.timeout_seconds' => 10,
            'subscription.gateways.razorpay.key_id' => 'rzp_test_key',
            'subscription.gateways.razorpay.key_secret' => 'rzp_test_secret',
            'subscription.gateways.razorpay.webhook_secret' => 'RZP_WH_SEC',
        ]);

        $this->owner = new User;
        $this->owner->forceFill([
            'id' => 'OWNER-PTM',
            'name' => 'Owner PTM',
            'email' => 'ownerptm@example.com',
            'role' => 'OWNER',
            'status' => 'ACTIVE',
            'is_active' => true,
        ]);
        $this->owner->save();

        $this->superUser = new User;
        $this->superUser->forceFill([
            'id' => 'SU-PTM',
            'name' => 'SuperUser PTM',
            'email' => 'suptm@example.com',
            'role' => 'SUPER_ADMIN',
            'status' => 'ACTIVE',
            'is_active' => true,
        ]);
        $this->superUser->save();

        $biz = new Business;
        $biz->forceFill([
            'id' => 'BIZ-PTM',
            'owner_uid' => 'OWNER-PTM',
            'name' => 'Paytm Test Biz',
            'status' => 'ACTIVE',
            'is_deleted' => 0,
            'payload' => ['businessId' => 'BIZ-PTM', 'ownerUid' => 'OWNER-PTM'],
        ]);
        $biz->save();

        $this->plan = Plan::create([
            'code' => 'PTM_STD',
            'name' => 'Paytm Test Plan',
            'visibility' => Plan::VISIBILITY_PUBLIC,
            'price_paise' => 19900,
            'currency' => 'INR',
            'duration_seconds' => 2592000,
            'plan_version' => 1,
            'is_active' => true,
        ]);
        PlanFeature::create(['plan_id' => $this->plan->id, 'feature_key' => 'pos.basic', 'is_enabled' => true]);
        PlanLimit::create(['plan_id' => $this->plan->id, 'limit_key' => 'max_outlets', 'limit_value' => 1, 'limit_period' => 'LIFETIME']);
    }

    private function freshHttpFake(array|callable $stubs): void
    {
        Http::swap(new HttpFactory);
        Http::fake($stubs);
    }

    private function configurePaytmSandboxReady(bool $enableInDb = false): void
    {
        config([
            'subscription.gateways.paytm.merchant_id' => self::TEST_MID,
            'subscription.gateways.paytm.merchant_key' => self::TEST_MKEY,
            'subscription.gateways.paytm.website' => self::TEST_WEBSITE,
            'subscription.gateways.paytm.channel_id' => 'WEB',
            'subscription.gateways.paytm.callback_url' => self::TEST_CALLBACK,
            'subscription.gateways.paytm.mode' => 'SANDBOX',
            'subscription.gateways.paytm.sandbox_base_url' => 'https://securestage.paytmpayments.com',
            'subscription.gateways.paytm.production_base_url' => 'https://secure.paytmpayments.com',
            'subscription.gateways.paytm.sandbox_verified' => true,
        ]);

        if ($enableInDb) {
            PaymentGatewayConfig::updateOrCreate(
                ['provider' => PaymentGatewayConfig::PROVIDER_PAYTM],
                ['display_name' => 'Paytm', 'is_enabled' => true, 'priority' => 1, 'mode' => 'SANDBOX']
            );
        }
    }

    /**
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>
     */
    private function signPaytmEnvelope(array $body, string $key = self::TEST_MKEY): array
    {
        $bodyJson = json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $sig = PaytmChecksum::generateSignature($bodyJson, $key);

        return [
            'head' => [
                'responseTimestamp' => '1765890000000',
                'version' => 'v1',
                'signature' => $sig,
            ],
            'body' => $body,
        ];
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    private function signFlatPaytmParams(array $params, string $key = self::TEST_MKEY): array
    {
        $checksum = PaytmChecksum::generateSignature($params, $key);

        return array_merge($params, ['CHECKSUMHASH' => $checksum]);
    }

    /**
     * @return array{payment: SubscriptionPayment, attempt: SubscriptionPaymentAttempt}
     */
    private function createInitiatedPaytmAttempt(string $orderId, int $amountPaise = 19900, string $businessId = 'BIZ-PTM'): array
    {
        $payment = SubscriptionPayment::create([
            'business_id' => $businessId,
            'plan_id' => $this->plan->id,
            'payment_type' => SubscriptionPayment::TYPE_PUBLIC_PURCHASE,
            'amount_paise' => $amountPaise,
            'currency' => 'INR',
            'gateway_provider' => PaymentGatewayConfig::PROVIDER_PAYTM,
            'idempotency_key' => 'idem-'.$orderId,
            'status' => SubscriptionPayment::STATUS_INITIATED,
            'initiated_at' => now('UTC'),
        ]);

        $attempt = SubscriptionPaymentAttempt::create([
            'subscription_payment_id' => (string) $payment->id,
            'business_id' => $businessId,
            'attempt_number' => 1,
            'gateway_provider' => PaymentGatewayConfig::PROVIDER_PAYTM,
            'attempt_status' => SubscriptionPaymentAttempt::STATUS_INITIATED,
            'gateway_idempotency_key' => "{$payment->id}:attempt:1:PAYTM",
            'external_order_id' => $orderId,
        ]);

        return ['payment' => $payment, 'attempt' => $attempt];
    }

    public function test_valid_and_invalid_paytm_checksum_sdk_verification(): void
    {
        $this->configurePaytmSandboxReady();
        $adapter = app(PaytmGatewayAdapter::class);
        $this->assertTrue($adapter->hasOfficialSdk());

        // 1. Valid flat CHECKSUMHASH form-urlencoded
        $flat = $this->signFlatPaytmParams([
            'MID' => self::TEST_MID,
            'ORDERID' => 'ORD_CHK_1',
            'TXNID' => 'TXN_CHK_1',
            'TXNAMOUNT' => '199.00',
            'CURRENCY' => 'INR',
            'STATUS' => 'TXN_SUCCESS',
        ]);
        $formBody = http_build_query($flat, '', '&', PHP_QUERY_RFC3986);
        $this->assertTrue($adapter->verifyWebhookSignature($formBody, ['content-type' => 'application/x-www-form-urlencoded']));

        // Tampered TXNAMOUNT rejects cleanly
        $tamperedForm = http_build_query(array_merge($flat, ['TXNAMOUNT' => '1.00']), '', '&', PHP_QUERY_RFC3986);
        $this->assertFalse($adapter->verifyWebhookSignature($tamperedForm, ['content-type' => 'application/x-www-form-urlencoded']));

        // Invalid garbage CHECKSUMHASH fails closed without throwing
        $badChecksum = http_build_query(array_merge($flat, ['CHECKSUMHASH' => 'not-a-valid-checksum']), '', '&', PHP_QUERY_RFC3986);
        $this->assertFalse($adapter->verifyWebhookSignature($badChecksum, ['content-type' => 'application/x-www-form-urlencoded']));

        // Nested array value injection in JSON flat callback fails closed cleanly
        $nestedJson = json_encode(array_merge($flat, ['EXTRA' => ['nested' => 'array']]), JSON_THROW_ON_ERROR);
        $this->assertFalse($adapter->verifyWebhookSignature($nestedJson, ['content-type' => 'application/json']));

        // Malformed non-JSON fails closed
        $this->assertFalse($adapter->verifyWebhookSignature('{invalid-json', ['content-type' => 'application/json']));

        // 2. Valid envelope JSON signature passes; tampered body rejects
        $envelope = $this->signPaytmEnvelope([
            'mid' => self::TEST_MID,
            'orderId' => 'ORD_CHK_2',
            'txnId' => 'TXN_CHK_2',
            'txnAmount' => '199.00',
            'currency' => 'INR',
            'status' => 'TXN_SUCCESS',
        ]);
        $envRaw = json_encode($envelope, JSON_THROW_ON_ERROR);
        $this->assertTrue($adapter->verifyWebhookSignature($envRaw, ['content-type' => 'application/json']));

        $envelope['body']['txnAmount'] = '1.00';
        $tamperedEnvRaw = json_encode($envelope, JSON_THROW_ON_ERROR);
        $this->assertFalse($adapter->verifyWebhookSignature($tamperedEnvRaw, ['content-type' => 'application/json']));
    }

    public function test_missing_credentials_and_unverified_sandbox_keep_readiness_false_and_block_superuser_enable(): void
    {
        $adapter = app(PaytmGatewayAdapter::class);

        // SDK installed alone is NOT ready
        $this->assertTrue($adapter->hasOfficialSdk());
        $this->assertFalse($adapter->isConfigured());
        $this->assertFalse($adapter->isIntegrationReady());
        $this->assertStringContainsString('PaytmChecksum', (string) $adapter->readinessReason());

        // Each missing configuration field keeps isConfigured() and isIntegrationReady() false
        $requiredKeys = ['merchant_id', 'merchant_key', 'website', 'callback_url'];
        foreach ($requiredKeys as $missingKey) {
            $this->configurePaytmSandboxReady();
            config(["subscription.gateways.paytm.{$missingKey}" => null]);
            $this->assertFalse($adapter->isConfigured(), "Expected false when {$missingKey} is missing.");
            $this->assertFalse($adapter->isIntegrationReady(), "Expected not ready when {$missingKey} is missing.");
        }

        // Invalid callback_url or non-https base_url keeps isConfigured() false
        $this->configurePaytmSandboxReady();
        config(['subscription.gateways.paytm.callback_url' => 'javascript:alert(1)']);
        $this->assertFalse($adapter->isConfigured());
        $this->assertFalse($adapter->isIntegrationReady());

        $this->configurePaytmSandboxReady();
        config(['subscription.gateways.paytm.sandbox_base_url' => 'http://insecure.paytm.test']);
        $this->assertFalse($adapter->isConfigured());
        $this->assertFalse($adapter->isIntegrationReady());

        // All config + SDK valid, but sandbox_verified === false -> STILL not integration-ready and SuperUser cannot enable
        $this->configurePaytmSandboxReady();
        config(['subscription.gateways.paytm.sandbox_verified' => false]);
        $this->assertTrue($adapter->isConfigured());
        $this->assertFalse($adapter->isIntegrationReady());

        $notReadyOrder = $adapter->createOrder($this->createInitiatedPaytmAttempt('ORD_UNREADY')['payment'], 'idem-unready');
        $this->assertFalse($notReadyOrder->succeeded);
        $this->assertSame('PAYTM_INTEGRATION_NOT_READY', $notReadyOrder->errorCode);

        Sanctum::actingAs($this->superUser);
        $this->putJson('/api/v1/superuser/payment-gateways/PAYTM', [
            'is_enabled' => true,
            'reason' => 'Must remain blocked before sandbox verification',
        ])->assertStatus(422)->assertJsonPath('code', 'GATEWAY_INTEGRATION_NOT_READY');
    }

    public function test_sandbox_and_production_modes_select_matching_paytm_endpoints(): void
    {
        $this->configurePaytmSandboxReady(enableInDb: true);
        $capturedUrls = [];

        $this->freshHttpFake(function (HttpClientRequest $request) use (&$capturedUrls) {
            $capturedUrls[] = $request->url();
            $body = json_decode($request->body(), true)['body'] ?? [];
            $resp = $this->signPaytmEnvelope([
                'mid' => self::TEST_MID,
                'orderId' => (string) ($body['orderId'] ?? ''),
                'resultInfo' => ['resultStatus' => 'S', 'resultCode' => '0000', 'resultMsg' => 'Success'],
                'txnToken' => 'tok_env_1',
            ]);

            return Http::response($resp, 200);
        });

        $adapter = app(PaytmGatewayAdapter::class);
        $payment = $this->createInitiatedPaytmAttempt('ORD_MODE_1')['payment'];

        $adapter->createOrder($payment, 'idem-mode-sbx', ['attempt_number' => 1]);
        PaymentGatewayConfig::where('provider', PaymentGatewayConfig::PROVIDER_PAYTM)->update(['mode' => 'PRODUCTION']);
        $adapter->createOrder($payment, 'idem-mode-prd', ['attempt_number' => 2]);

        $this->assertCount(2, $capturedUrls);
        $this->assertStringStartsWith('https://securestage.paytmpayments.com/theia/api/v1/initiateTransaction', $capturedUrls[0]);
        $this->assertStringStartsWith('https://secure.paytmpayments.com/theia/api/v1/initiateTransaction', $capturedUrls[1]);
    }

    public function test_successful_transaction_initiation_with_mocked_txn_token_leaves_payment_unverified(): void
    {
        $this->configurePaytmSandboxReady(enableInDb: true);
        $capturedRequest = null;

        $this->freshHttpFake(function (HttpClientRequest $request) use (&$capturedRequest) {
            $capturedRequest = $request;
            $decoded = json_decode($request->body(), true);
            $orderId = (string) ($decoded['body']['orderId'] ?? '');

            // Verify outbound request body signature with official PaytmChecksum
            $bodyJson = json_encode($decoded['body'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            $this->assertTrue(PaytmChecksum::verifySignature($bodyJson, self::TEST_MKEY, (string) ($decoded['head']['signature'] ?? '')));

            return Http::response($this->signPaytmEnvelope([
                'mid' => self::TEST_MID,
                'orderId' => $orderId,
                'resultInfo' => ['resultStatus' => 'S', 'resultCode' => '0000', 'resultMsg' => 'Success'],
                'txnToken' => 'ptm_txn_token_verified_123',
                'isPromoCodeValid' => false,
                'authenticated' => false,
            ]), 200);
        });

        Sanctum::actingAs($this->owner);
        $response = $this->postJson('/api/v1/subscriptions/purchases', [
            'business_id' => 'BIZ-PTM',
            'plan_id' => $this->plan->id,
            'idempotency_key' => 'idem-ptm-init-1',
        ])->assertStatus(201);

        $response
            ->assertJsonPath('data.fallback_used', false)
            ->assertJsonPath('data.checkout.gateway', PaymentGatewayConfig::PROVIDER_PAYTM)
            ->assertJsonPath('data.checkout.mid', self::TEST_MID)
            ->assertJsonPath('data.checkout.txn_token', 'ptm_txn_token_verified_123')
            ->assertJsonPath('data.checkout.txn_amount', '199.00')
            ->assertJsonPath('data.checkout.currency', 'INR')
            ->assertJsonPath('data.checkout.callback_url', self::TEST_CALLBACK)
            ->assertJsonPath('data.payment.status', SubscriptionPayment::STATUS_INITIATED);

        $this->assertNotNull($capturedRequest);
        $sent = json_decode($capturedRequest->body(), true);
        $this->assertSame('Payment', $sent['body']['requestType']);
        $this->assertSame(self::TEST_MID, $sent['body']['mid']);
        $this->assertSame(self::TEST_WEBSITE, $sent['body']['websiteName']);
        $this->assertSame('199.00', $sent['body']['txnAmount']['value']);
        $this->assertSame('INR', $sent['body']['txnAmount']['currency']);
        $this->assertSame('BIZ-PTM', $sent['body']['userInfo']['custId']);

        // Payment initiation must NEVER verify payment or grant entitlement
        $this->assertSame(0, BusinessSubscription::where('business_id', 'BIZ-PTM')->count());
    }

    public function test_invalid_initiate_response_signature_and_identity_mismatch_fail_closed(): void
    {
        $this->configurePaytmSandboxReady();
        $adapter = app(PaytmGatewayAdapter::class);
        $payment = $this->createInitiatedPaytmAttempt('ORD_INIT_SIG')['payment'];

        // Bad signature
        $this->freshHttpFake([
            'https://securestage.paytmpayments.com/*' => Http::response([
                'head' => ['signature' => 'forged-signature'],
                'body' => [
                    'mid' => self::TEST_MID,
                    'orderId' => "NB_".strtoupper(str_replace('-', '', (string) $payment->id)).'_A1',
                    'resultInfo' => ['resultStatus' => 'S', 'resultCode' => '0000', 'resultMsg' => 'Success'],
                    'txnToken' => 'forged_tok',
                ],
            ], 200),
        ]);

        $badSigResult = $adapter->createOrder($payment, 'idem-bad-sig', ['attempt_number' => 1]);
        $this->assertFalse($badSigResult->succeeded);
        $this->assertSame(SubscriptionPaymentAttempt::FAILURE_SIGNATURE_INVALID, $badSigResult->failureClassification);
        $this->assertSame('PAYTM_INVALID_RESPONSE_SIGNATURE', $badSigResult->errorCode);

        // Valid signature but mismatched MID
        $this->freshHttpFake([
            'https://securestage.paytmpayments.com/*' => Http::response($this->signPaytmEnvelope([
                'mid' => 'OTHER_MID_999',
                'orderId' => "NB_".strtoupper(str_replace('-', '', (string) $payment->id)).'_A1',
                'resultInfo' => ['resultStatus' => 'S', 'resultCode' => '0000', 'resultMsg' => 'Success'],
                'txnToken' => 'tok_other_mid',
            ]), 200),
        ]);

        $badMidResult = $adapter->createOrder($payment, 'idem-bad-mid', ['attempt_number' => 1]);
        $this->assertFalse($badMidResult->succeeded);
        $this->assertSame(SubscriptionPaymentAttempt::FAILURE_OWNERSHIP_MISMATCH, $badMidResult->failureClassification);
        $this->assertSame('PAYTM_RESPONSE_IDENTITY_MISMATCH', $badMidResult->errorCode);
    }

    public function test_transaction_initiation_timeout_uses_reconciliation_and_outage_fails_over_to_razorpay(): void
    {
        $this->configurePaytmSandboxReady(enableInDb: true);

        // 1. Timeout on initiate -> reconciles status first (no immediate Razorpay charge while PENDING -> 409)
        $this->freshHttpFake([
            'https://securestage.paytmpayments.com/theia/api/v1/initiateTransaction*' => function () {
                throw new ConnectionException('cURL timeout');
            },
            'https://securestage.paytmpayments.com/v3/order/status' => function (HttpClientRequest $req) {
                $body = json_decode($req->body(), true)['body'];

                return Http::response($this->signPaytmEnvelope([
                    'mid' => self::TEST_MID,
                    'orderId' => $body['orderId'],
                    'resultInfo' => ['resultStatus' => 'PENDING', 'resultCode' => '400', 'resultMsg' => 'Pending'],
                ]), 200);
            },
            'https://api.razorpay.com/v1/orders' => Http::response(['id' => 'order_should_not_call'], 200),
        ]);

        Sanctum::actingAs($this->owner);
        $this->postJson('/api/v1/subscriptions/purchases', [
            'business_id' => 'BIZ-PTM',
            'plan_id' => $this->plan->id,
            'idempotency_key' => 'idem-ptm-to-pend',
        ])->assertStatus(409)
            ->assertJsonPath('code', 'GATEWAY_RECONCILIATION_PENDING')
            ->assertJsonPath('errors.fallback_attempted', false);

        // 2. Confirmed HTTP 503 outage on Paytm triggers automatic failover to Razorpay priority 2
        $this->freshHttpFake([
            'https://securestage.paytmpayments.com/theia/api/v1/initiateTransaction*' => Http::response(['message' => 'Service unavailable'], 503),
            'https://api.razorpay.com/v1/orders' => Http::response(['id' => 'order_RZP_AFTER_PTM_503', 'status' => 'created'], 200),
        ]);

        $this->postJson('/api/v1/subscriptions/purchases', [
            'business_id' => 'BIZ-PTM',
            'plan_id' => $this->plan->id,
            'idempotency_key' => 'idem-ptm-503-fb',
        ])->assertStatus(201)
            ->assertJsonPath('data.fallback_used', true)
            ->assertJsonPath('data.checkout.gateway', PaymentGatewayConfig::PROVIDER_RAZORPAY)
            ->assertJsonPath('data.checkout.order_id', 'order_RZP_AFTER_PTM_503');
    }

    public function test_paytm_customer_decline_never_triggers_failover(): void
    {
        $this->configurePaytmSandboxReady(enableInDb: true);
        $razorpayCalled = false;

        $this->freshHttpFake([
            'https://securestage.paytmpayments.com/theia/api/v1/initiateTransaction*' => function (HttpClientRequest $req) {
                $body = json_decode($req->body(), true)['body'];

                return Http::response($this->signPaytmEnvelope([
                    'mid' => self::TEST_MID,
                    'orderId' => $body['orderId'],
                    'resultInfo' => ['resultStatus' => 'F', 'resultCode' => '227', 'resultMsg' => 'Payment declined by bank'],
                ]), 200);
            },
            'https://api.razorpay.com/v1/orders' => function () use (&$razorpayCalled) {
                $razorpayCalled = true;

                return Http::response(['id' => 'order_rzp_never'], 200);
            },
        ]);

        Sanctum::actingAs($this->owner);
        $this->postJson('/api/v1/subscriptions/purchases', [
            'business_id' => 'BIZ-PTM',
            'plan_id' => $this->plan->id,
            'idempotency_key' => 'idem-ptm-decl-1',
        ])->assertStatus(402)
            ->assertJsonPath('code', 'PAYMENT_CUSTOMER_DECLINED')
            ->assertJsonPath('errors.fallback_attempted', false);

        $this->assertFalse($razorpayCalled);
        $this->assertSame(0, BusinessSubscription::where('business_id', 'BIZ-PTM')->count());
    }

    public function test_successful_transaction_status_verification_marks_verified_and_activates_entitlement(): void
    {
        $this->configurePaytmSandboxReady();
        $setup = $this->createInitiatedPaytmAttempt('ORD_REC_PAID', 19950);

        $this->freshHttpFake([
            'https://securestage.paytmpayments.com/v3/order/status' => function (HttpClientRequest $req) {
                $decoded = json_decode($req->body(), true);
                $bodyJson = json_encode($decoded['body'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
                $this->assertTrue(PaytmChecksum::verifySignature($bodyJson, self::TEST_MKEY, (string) $decoded['head']['signature']));

                return Http::response($this->signPaytmEnvelope([
                    'mid' => self::TEST_MID,
                    'orderId' => 'ORD_REC_PAID',
                    'txnId' => 'PTM_TXN_REC_19950',
                    'txnAmount' => '199.50',
                    'currency' => 'INR',
                    'resultInfo' => ['resultStatus' => 'TXN_SUCCESS', 'resultCode' => '01', 'resultMsg' => 'Txn Success'],
                ]), 200);
            },
        ]);

        Sanctum::actingAs($this->superUser);
        $this->postJson("/api/v1/superuser/payments/{$setup['payment']->id}/reconcile")
            ->assertStatus(200)
            ->assertJsonPath('data.reconciled', true)
            ->assertJsonPath('data.status', SubscriptionPayment::STATUS_VERIFIED)
            ->assertJsonPath('data.payment.payment_reference', 'PTM_TXN_REC_19950');

        $this->assertSame(1, BusinessSubscription::where('business_id', 'BIZ-PTM')->count());
    }

    public function test_pending_and_failed_transaction_statuses_map_safely_and_never_grant_entitlement(): void
    {
        $this->configurePaytmSandboxReady();
        $adapter = app(PaytmGatewayAdapter::class);

        // 1. Pending
        $pendingSetup = $this->createInitiatedPaytmAttempt('ORD_STAT_PEND');
        $this->freshHttpFake([
            'https://securestage.paytmpayments.com/v3/order/status' => Http::response($this->signPaytmEnvelope([
                'mid' => self::TEST_MID,
                'orderId' => 'ORD_STAT_PEND',
                'resultInfo' => ['resultStatus' => 'PENDING', 'resultCode' => '400', 'resultMsg' => 'Transaction status pending'],
            ]), 200),
        ]);
        $pendingRes = $adapter->fetchTransactionStatus($pendingSetup['payment'], $pendingSetup['attempt']);
        $this->assertSame(GatewayStatusResult::OUTCOME_PENDING_UNKNOWN, $pendingRes->outcome);

        // 2. Customer decline failure
        $declineSetup = $this->createInitiatedPaytmAttempt('ORD_STAT_DECL');
        $this->freshHttpFake([
            'https://securestage.paytmpayments.com/v3/order/status' => Http::response($this->signPaytmEnvelope([
                'mid' => self::TEST_MID,
                'orderId' => 'ORD_STAT_DECL',
                'txnId' => 'PTM_DECL_1',
                'resultInfo' => ['resultStatus' => 'TXN_FAILURE', 'resultCode' => '227', 'resultMsg' => 'Insufficient balance declined'],
            ]), 200),
        ]);
        $declineRes = $adapter->fetchTransactionStatus($declineSetup['payment'], $declineSetup['attempt']);
        $this->assertSame(GatewayStatusResult::OUTCOME_CUSTOMER_DECLINED, $declineRes->outcome);
        $this->assertSame(SubscriptionPaymentAttempt::FAILURE_CUSTOMER_DECLINED, $declineRes->failureClassification);

        // 3. Technical failure
        $failSetup = $this->createInitiatedPaytmAttempt('ORD_STAT_FAIL');
        $this->freshHttpFake([
            'https://securestage.paytmpayments.com/v3/order/status' => Http::response($this->signPaytmEnvelope([
                'mid' => self::TEST_MID,
                'orderId' => 'ORD_STAT_FAIL',
                'txnId' => 'PTM_FAIL_1',
                'resultInfo' => ['resultStatus' => 'TXN_FAILURE', 'resultCode' => '501', 'resultMsg' => 'System error at bank switch'],
            ]), 200),
        ]);
        $failRes = $adapter->fetchTransactionStatus($failSetup['payment'], $failSetup['attempt']);
        $this->assertSame(GatewayStatusResult::OUTCOME_FAILED, $failRes->outcome);
        $this->assertSame(SubscriptionPaymentAttempt::FAILURE_GATEWAY_TECHNICAL_ERROR, $failRes->failureClassification);

        $this->assertSame(0, BusinessSubscription::where('business_id', 'BIZ-PTM')->count());
    }

    public function test_status_verification_invalid_checksum_mid_mismatch_and_amount_mismatch_fail_closed(): void
    {
        $this->configurePaytmSandboxReady();
        $adapter = app(PaytmGatewayAdapter::class);
        $setup = $this->createInitiatedPaytmAttempt('ORD_STAT_SEC', 19900);

        // 1. Invalid response signature
        $this->freshHttpFake([
            'https://securestage.paytmpayments.com/v3/order/status' => Http::response([
                'head' => ['signature' => 'invalid-status-sig'],
                'body' => [
                    'mid' => self::TEST_MID,
                    'orderId' => 'ORD_STAT_SEC',
                    'txnId' => 'TXN_BAD_SIG',
                    'txnAmount' => '199.00',
                    'currency' => 'INR',
                    'resultInfo' => ['resultStatus' => 'TXN_SUCCESS', 'resultCode' => '01'],
                ],
            ], 200),
        ]);
        $resSig = $adapter->fetchTransactionStatus($setup['payment'], $setup['attempt']);
        $this->assertSame(GatewayStatusResult::OUTCOME_PENDING_UNKNOWN, $resSig->outcome);
        $this->assertSame('PAYTM_INVALID_STATUS_SIGNATURE', $resSig->errorCode);

        // 2. MID mismatch (signed with our key, wrong MID inside body)
        $this->freshHttpFake([
            'https://securestage.paytmpayments.com/v3/order/status' => Http::response($this->signPaytmEnvelope([
                'mid' => 'DIFFERENT_MID_XYZ',
                'orderId' => 'ORD_STAT_SEC',
                'txnId' => 'TXN_BAD_MID',
                'txnAmount' => '199.00',
                'currency' => 'INR',
                'resultInfo' => ['resultStatus' => 'TXN_SUCCESS', 'resultCode' => '01'],
            ]), 200),
        ]);
        $resMid = $adapter->fetchTransactionStatus($setup['payment'], $setup['attempt']);
        $this->assertSame(GatewayStatusResult::OUTCOME_PENDING_UNKNOWN, $resMid->outcome);
        $this->assertSame('PAYTM_MID_MISMATCH', $resMid->errorCode);

        // 3. Amount mismatch ('100.00' != 19900 paise)
        $this->freshHttpFake([
            'https://securestage.paytmpayments.com/v3/order/status' => Http::response($this->signPaytmEnvelope([
                'mid' => self::TEST_MID,
                'orderId' => 'ORD_STAT_SEC',
                'txnId' => 'TXN_BAD_AMT',
                'txnAmount' => '100.00',
                'currency' => 'INR',
                'resultInfo' => ['resultStatus' => 'TXN_SUCCESS', 'resultCode' => '01'],
            ]), 200),
        ]);
        $resAmt = $adapter->fetchTransactionStatus($setup['payment'], $setup['attempt']);
        $this->assertSame(GatewayStatusResult::OUTCOME_PENDING_UNKNOWN, $resAmt->outcome);
        $this->assertSame('PAYTM_AMOUNT_MISMATCH', $resAmt->errorCode);

        // 4. Malformed / unknown status
        $this->freshHttpFake([
            'https://securestage.paytmpayments.com/v3/order/status' => Http::response($this->signPaytmEnvelope([
                'mid' => self::TEST_MID,
                'orderId' => 'ORD_STAT_SEC',
                'resultInfo' => ['resultStatus' => 'WEIRD_STATUS', 'resultCode' => '999'],
            ]), 200),
        ]);
        $resUnknown = $adapter->fetchTransactionStatus($setup['payment'], $setup['attempt']);
        $this->assertSame(GatewayStatusResult::OUTCOME_PENDING_UNKNOWN, $resUnknown->outcome);
        $this->assertSame('PAYTM_STATUS_UNKNOWN', $resUnknown->errorCode);

        $this->assertSame(0, BusinessSubscription::where('business_id', 'BIZ-PTM')->count());
    }

    public function test_json_and_form_urlencoded_paytm_callbacks_validate_checksum_mid_amount_and_order(): void
    {
        $this->configurePaytmSandboxReady();

        // 1. Missing or invalid CHECKSUMHASH rejected with 401
        $setup1 = $this->createInitiatedPaytmAttempt('ORD_CB_FORM_1');
        $unsignedForm = http_build_query([
            'MID' => self::TEST_MID,
            'ORDERID' => 'ORD_CB_FORM_1',
            'TXNID' => 'PTM_TXN_UNSIGNED',
            'TXNAMOUNT' => '199.00',
            'CURRENCY' => 'INR',
            'STATUS' => 'TXN_SUCCESS',
        ]);
        $this->call('POST', '/api/v1/webhooks/payments/paytm', [], [], [], [
            'CONTENT_TYPE' => 'application/x-www-form-urlencoded',
        ], $unsignedForm)->assertStatus(401)->assertJsonPath('code', 'INVALID_WEBHOOK_SIGNATURE');

        $badChecksumForm = $unsignedForm.'&CHECKSUMHASH=forged_checksum';
        $this->call('POST', '/api/v1/webhooks/payments/paytm', [], [], [], [
            'CONTENT_TYPE' => 'application/x-www-form-urlencoded',
        ], $badChecksumForm)->assertStatus(401)->assertJsonPath('code', 'INVALID_WEBHOOK_SIGNATURE');

        // Duplicate-key parameter pollution attempt fails closed cleanly
        $this->call('POST', '/api/v1/webhooks/payments/paytm', [], [], [], [
            'CONTENT_TYPE' => 'application/x-www-form-urlencoded',
        ], $badChecksumForm.'&TXNAMOUNT=1.00')->assertStatus(401);

        // 2. Signed form-urlencoded with wrong MID -> 403 WEBHOOK_MERCHANT_MISMATCH
        $wrongMidForm = http_build_query($this->signFlatPaytmParams([
            'MID' => 'WRONG_MID',
            'ORDERID' => 'ORD_CB_FORM_1',
            'TXNID' => 'PTM_TXN_WRONG_MID',
            'TXNAMOUNT' => '199.00',
            'CURRENCY' => 'INR',
            'STATUS' => 'TXN_SUCCESS',
        ]), '', '&', PHP_QUERY_RFC3986);
        $this->call('POST', '/api/v1/webhooks/payments/paytm', [], [], [], [
            'CONTENT_TYPE' => 'application/x-www-form-urlencoded',
        ], $wrongMidForm)->assertStatus(403)->assertJsonPath('code', 'WEBHOOK_MERCHANT_MISMATCH');

        // 3. Valid signed form-urlencoded callback succeeds and activates once
        $validForm = http_build_query($this->signFlatPaytmParams([
            'MID' => self::TEST_MID,
            'ORDERID' => 'ORD_CB_FORM_1',
            'TXNID' => 'PTM_TXN_FORM_OK',
            'TXNAMOUNT' => '199.00',
            'CURRENCY' => 'INR',
            'STATUS' => 'TXN_SUCCESS',
            'RESPCODE' => '01',
            'RESPMSG' => 'Txn Success',
            'MERC_UNQ_REF' => (string) $setup1['payment']->id,
        ]), '', '&', PHP_QUERY_RFC3986);

        $this->call('POST', '/api/v1/webhooks/payments/paytm', [], [], [], [
            'CONTENT_TYPE' => 'application/x-www-form-urlencoded',
        ], $validForm)->assertStatus(200)
            ->assertJsonPath('data.processed', true)
            ->assertJsonPath('data.payment_status', SubscriptionPayment::STATUS_VERIFIED);

        // 4. Valid signed JSON callback for another payment also works cleanly
        $setup2 = $this->createInitiatedPaytmAttempt('ORD_CB_JSON_2');
        $jsonPayload = json_encode($this->signFlatPaytmParams([
            'MID' => self::TEST_MID,
            'ORDERID' => 'ORD_CB_JSON_2',
            'TXNID' => 'PTM_TXN_JSON_OK',
            'TXNAMOUNT' => '199.00',
            'CURRENCY' => 'INR',
            'STATUS' => 'TXN_SUCCESS',
            'MERC_UNQ_REF' => (string) $setup2['payment']->id,
        ]), JSON_THROW_ON_ERROR);

        $this->call('POST', '/api/v1/webhooks/payments/paytm', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
        ], $jsonPayload)->assertStatus(200)
            ->assertJsonPath('data.processed', true)
            ->assertJsonPath('data.payment_status', SubscriptionPayment::STATUS_VERIFIED);
    }

    public function test_paytm_webhook_idempotency_preserves_canonical_hash_fallback_and_payment_reference_checks(): void
    {
        $this->configurePaytmSandboxReady();
        $setupA = $this->createInitiatedPaytmAttempt('ORD_IDEM_PTM_1');

        // 1. Exact duplicate form-urlencoded delivery replays idempotently via canonical payload SHA-256 fallback
        $formBody = http_build_query($this->signFlatPaytmParams([
            'MID' => self::TEST_MID,
            'ORDERID' => 'ORD_IDEM_PTM_1',
            'TXNID' => 'PTM_SHARED_TXN_1',
            'TXNAMOUNT' => '199.00',
            'CURRENCY' => 'INR',
            'STATUS' => 'TXN_SUCCESS',
        ]), '', '&', PHP_QUERY_RFC3986);

        $this->call('POST', '/api/v1/webhooks/payments/paytm', [], [], [], [
            'CONTENT_TYPE' => 'application/x-www-form-urlencoded',
        ], $formBody)->assertStatus(200)->assertJsonPath('data.idempotent_replay', false);

        $this->call('POST', '/api/v1/webhooks/payments/paytm', [], [], [], [
            'CONTENT_TYPE' => 'application/x-www-form-urlencoded',
        ], $formBody)->assertStatus(200)->assertJsonPath('data.idempotent_replay', true);

        $inbox = GatewayWebhookEventRecord::where('gateway_provider', PaymentGatewayConfig::PROVIDER_PAYTM)->firstOrFail();
        $this->assertSame(GatewayWebhookEventRecord::SOURCE_PAYLOAD_SHA256_FALLBACK, $inbox->event_id_source);
        $this->assertStringStartsWith('sha256:', $inbox->gateway_event_id);
        $this->assertSame(2, $inbox->delivery_count);

        // 2. Distinct callback (different salt/CHECKSUMHASH/JSON body) referencing the SAME TXNID on Business B
        //    is processed as a separate event and rejected by verified_reference_slot (409 DUPLICATE_PAYMENT_REFERENCE)
        Business::create(['id' => 'BIZ-PTM-2', 'owner_uid' => 'OWNER-PTM', 'name' => 'Second Paytm Biz']);
        $this->createInitiatedPaytmAttempt('ORD_IDEM_PTM_B', 19900, 'BIZ-PTM-2');

        $bizBPayload = json_encode($this->signFlatPaytmParams([
            'MID' => self::TEST_MID,
            'ORDERID' => 'ORD_IDEM_PTM_B',
            'TXNID' => 'PTM_SHARED_TXN_1',
            'TXNAMOUNT' => '199.00',
            'CURRENCY' => 'INR',
            'STATUS' => 'TXN_SUCCESS',
        ]), JSON_THROW_ON_ERROR);

        $this->call('POST', '/api/v1/webhooks/payments/paytm', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
        ], $bizBPayload)->assertStatus(409)->assertJsonPath('code', 'DUPLICATE_PAYMENT_REFERENCE');

        $this->assertSame(0, BusinessSubscription::where('business_id', 'BIZ-PTM-2')->count());
        $this->assertSame(2, GatewayWebhookEventRecord::where('gateway_provider', PaymentGatewayConfig::PROVIDER_PAYTM)->count());
    }

    public function test_razorpay_json_webhooks_remain_unchanged_and_reject_form_urlencoded(): void
    {
        $payment = SubscriptionPayment::create([
            'business_id' => 'BIZ-PTM',
            'plan_id' => $this->plan->id,
            'payment_type' => SubscriptionPayment::TYPE_PUBLIC_PURCHASE,
            'amount_paise' => 19900,
            'currency' => 'INR',
            'gateway_provider' => PaymentGatewayConfig::PROVIDER_RAZORPAY,
            'idempotency_key' => 'idem-rzp-unchanged',
            'status' => SubscriptionPayment::STATUS_INITIATED,
            'initiated_at' => now('UTC'),
        ]);
        SubscriptionPaymentAttempt::create([
            'subscription_payment_id' => (string) $payment->id,
            'business_id' => 'BIZ-PTM',
            'attempt_number' => 1,
            'gateway_provider' => PaymentGatewayConfig::PROVIDER_RAZORPAY,
            'attempt_status' => SubscriptionPaymentAttempt::STATUS_INITIATED,
            'gateway_idempotency_key' => "{$payment->id}:attempt:1:RAZORPAY",
            'external_order_id' => 'order_RZP_KEEP_1',
        ]);

        // Form-urlencoded cannot bypass Razorpay JSON contract
        $formBody = http_build_query(['order_id' => 'order_RZP_KEEP_1', 'status' => 'captured']);
        $this->call('POST', '/api/v1/webhooks/payments/razorpay', [], [], [], [
            'CONTENT_TYPE' => 'application/x-www-form-urlencoded',
            'HTTP_X_RAZORPAY_SIGNATURE' => hash_hmac('sha256', $formBody, 'RZP_WH_SEC'),
        ], $formBody)->assertStatus(400)->assertJsonPath('code', 'INVALID_WEBHOOK_PAYLOAD');

        // Normal Razorpay JSON + X-Razorpay-Event-Id works unchanged
        $rawJson = json_encode([
            'event' => 'payment.captured',
            'payload' => ['payment' => ['entity' => [
                'id' => 'pay_RZP_KEEP_1',
                'order_id' => 'order_RZP_KEEP_1',
                'amount' => 19900,
                'currency' => 'INR',
                'status' => 'captured',
                'notes' => ['subscription_payment_id' => (string) $payment->id],
            ]]],
        ], JSON_THROW_ON_ERROR);

        $this->call('POST', '/api/v1/webhooks/payments/razorpay', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_RAZORPAY_SIGNATURE' => hash_hmac('sha256', $rawJson, 'RZP_WH_SEC'),
            'HTTP_X_RAZORPAY_EVENT_ID' => 'evt_rzp_keep_1',
        ], $rawJson)->assertStatus(200)
            ->assertJsonPath('data.processed', true)
            ->assertJsonPath('data.payment_status', SubscriptionPayment::STATUS_VERIFIED);
    }
}
