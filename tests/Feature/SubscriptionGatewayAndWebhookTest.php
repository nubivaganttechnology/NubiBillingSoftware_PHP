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
use App\Models\SubscriptionAuditLog;
use App\Models\SubscriptionPayment;
use App\Models\SubscriptionPaymentAttempt;
use App\Models\SubscriptionPaymentEvent;
use App\Models\User;
use App\Services\Subscription\Gateway\GatewayOrderResult;
use App\Services\Subscription\Gateway\GatewayStatusResult;
use App\Services\Subscription\Gateway\GatewayWebhookEvent;
use App\Services\Subscription\Gateway\PaymentGatewayInterface;
use App\Services\Subscription\Gateway\PaytmGatewayAdapter;
use App\Services\Subscription\Gateway\RazorpayGatewayAdapter;
use App\Services\Subscription\Gateway\SubscriptionGatewayOrchestrator;
use App\Services\Subscription\SubscriptionPurchaseService;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use paytm\paytmchecksum\PaytmChecksum;
use Tests\TestCase;

class SubscriptionGatewayAndWebhookTest extends TestCase
{
    private User $owner;

    private User $admin;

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
            'subscription.gateways.paytm.merchant_id' => 'PTM_MID_1',
            'subscription.gateways.paytm.merchant_key' => 'PTM_KEY_1',
            'subscription.gateways.paytm.webhook_secret' => 'PTM_WH_SEC',
            'subscription.gateways.razorpay.key_id' => 'rzp_key_1',
            'subscription.gateways.razorpay.key_secret' => 'rzp_sec_1',
            'subscription.gateways.razorpay.webhook_secret' => 'RZP_WH_SEC',
        ]);

        $this->owner = new User;
        $this->owner->forceFill([
            'id' => 'OWNER-GW',
            'name' => 'Owner GW',
            'email' => 'ownergw@example.com',
            'role' => 'OWNER',
            'status' => 'ACTIVE',
            'is_active' => true,
        ]);
        $this->owner->save();

        $this->admin = new User;
        $this->admin->forceFill([
            'id' => 'ADMIN-GW',
            'name' => 'Admin GW',
            'email' => 'admingw@example.com',
            'role' => 'SUPER_ADMIN',
            'status' => 'ACTIVE',
            'is_active' => true,
        ]);
        $this->admin->save();

        $biz = new Business;
        $biz->forceFill([
            'id' => 'BIZ-GW',
            'owner_uid' => 'OWNER-GW',
            'name' => 'Gateway Biz',
            'status' => 'ACTIVE',
            'is_deleted' => 0,
            'payload' => ['businessId' => 'BIZ-GW', 'ownerUid' => 'OWNER-GW'],
        ]);
        $biz->save();

        $this->plan = Plan::create([
            'code' => 'GW_STD',
            'name' => 'Standard',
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

    public function test_gateway_migration_rollback_and_rerun(): void
    {
        $migration = require database_path('migrations/2026_12_10_000005_create_subscription_gateway_tables.php');
        $migration->down();
        $this->assertFalse(Schema::hasTable('payment_gateway_configs'));
        $this->assertFalse(Schema::hasTable('subscription_payment_attempts'));

        $migration->up();
        $this->assertTrue(Schema::hasTable('payment_gateway_configs'));
        $this->assertTrue(Schema::hasTable('subscription_payment_attempts'));
    }

    /**
     * Replace Laravel HTTP client stubs cleanly within a test method.
     *
     * @param  array<string, mixed>|callable  $stubs
     */
    private function freshHttpFake(array|callable $stubs): void
    {
        Http::swap(new HttpFactory);
        Http::fake($stubs);
    }

    private function bindTestPrimaryAdapter(
        callable $createOrderFn,
        ?callable $fetchStatusFn = null,
        ?callable $verifyWebhookFn = null,
        ?callable $parseWebhookFn = null,
    ): void {
        app()->instance('subscription.gateway.PAYTM', new class($createOrderFn, $fetchStatusFn, $verifyWebhookFn, $parseWebhookFn) implements PaymentGatewayInterface
        {
            public function __construct(
                private $createOrderFn,
                private $fetchStatusFn,
                private $verifyWebhookFn,
                private $parseWebhookFn,
            ) {}

            public function provider(): string
            {
                return PaymentGatewayConfig::PROVIDER_PAYTM;
            }

            public function isConfigured(): bool
            {
                return true;
            }

            public function isIntegrationReady(): bool
            {
                return true;
            }

            public function readinessReason(): ?string
            {
                return null;
            }

            public function createOrder(SubscriptionPayment $payment, string $gatewayIdempotencyKey, array $context = []): GatewayOrderResult
            {
                return ($this->createOrderFn)($payment, $gatewayIdempotencyKey, $context);
            }

            public function fetchTransactionStatus(SubscriptionPayment $payment, SubscriptionPaymentAttempt $attempt): GatewayStatusResult
            {
                if ($this->fetchStatusFn !== null) {
                    return ($this->fetchStatusFn)($payment, $attempt);
                }

                return new GatewayStatusResult(GatewayStatusResult::OUTCOME_PENDING_UNKNOWN, $attempt->external_order_id);
            }

            public function verifyWebhookSignature(string $rawBody, array $headers): bool
            {
                if ($this->verifyWebhookFn !== null) {
                    return (bool) ($this->verifyWebhookFn)($rawBody, $headers);
                }

                return false;
            }

            public function parseWebhookPayload(array $payload): GatewayWebhookEvent
            {
                if ($this->parseWebhookFn !== null) {
                    return ($this->parseWebhookFn)($payload);
                }

                return new GatewayWebhookEvent($this->provider(), GatewayWebhookEvent::STATUS_PENDING, null, null, null, null, null);
            }
        });
    }

    public function test_paytm_is_marked_not_integration_ready_cannot_be_enabled_and_razorpay_is_dynamic_primary(): void
    {
        $paytm = app(PaytmGatewayAdapter::class);
        $this->assertFalse($paytm->isIntegrationReady());
        $this->assertStringContainsString('PaytmChecksum', (string) $paytm->readinessReason());

        // Even with merchant_key configured, webhook verification fails closed without webhook_secret / readiness
        config(['subscription.gateways.paytm.webhook_secret' => null]);
        $this->assertFalse($paytm->verifyWebhookSignature('{"orderId":"x"}', ['x-paytm-signature' => 'anything']));

        Sanctum::actingAs($this->admin);
        // Gateway listing dynamically marks RAZORPAY as is_primary=true and PAYTM as not ready
        $list = $this->getJson('/api/v1/superuser/payment-gateways')->assertStatus(200);
        $paytmCfg = collect($list->json('data.gateways'))->firstWhere('provider', PaymentGatewayConfig::PROVIDER_PAYTM);
        $rzpCfg = collect($list->json('data.gateways'))->firstWhere('provider', PaymentGatewayConfig::PROVIDER_RAZORPAY);
        $this->assertFalse($paytmCfg['is_enabled']);
        $this->assertFalse($paytmCfg['is_primary']);
        $this->assertFalse($paytmCfg['is_integration_ready']);
        $this->assertTrue($rzpCfg['is_enabled']);
        $this->assertTrue($rzpCfg['is_primary']);
        $this->assertTrue($rzpCfg['is_integration_ready']);

        // SuperUser cannot enable unready PAYTM for live checkouts
        $this->putJson('/api/v1/superuser/payment-gateways/PAYTM', [
            'is_enabled' => true,
            'reason' => 'Attempt enable unready gateway',
        ])->assertStatus(422)->assertJsonPath('code', 'GATEWAY_INTEGRATION_NOT_READY');

        // Customer checkout routes directly to Razorpay while Paytm is unready; disabling Razorpay leaves 0 enabled
        $this->freshHttpFake([
            'https://api.razorpay.com/v1/orders' => Http::response(['id' => 'order_RZP_PRIMARY', 'status' => 'created'], 200),
        ]);

        Sanctum::actingAs($this->owner);
        $this->postJson('/api/v1/subscriptions/purchases', [
            'business_id' => 'BIZ-GW',
            'plan_id' => $this->plan->id,
            'idempotency_key' => 'idem-rzp-primary',
        ])->assertStatus(201)
            ->assertJsonPath('data.fallback_used', false)
            ->assertJsonPath('data.checkout.gateway', PaymentGatewayConfig::PROVIDER_RAZORPAY);

        Sanctum::actingAs($this->admin);
        $this->putJson('/api/v1/superuser/payment-gateways/RAZORPAY', [
            'is_enabled' => false,
            'reason' => 'All gateways maintenance',
        ])->assertStatus(200)->assertJsonPath('data.online_payment_available', false);

        Sanctum::actingAs($this->owner);
        $this->postJson('/api/v1/subscriptions/purchases', [
            'business_id' => 'BIZ-GW',
            'plan_id' => $this->plan->id,
            'idempotency_key' => 'idem-none-enabled',
        ])->assertStatus(503)->assertJsonPath('code', 'PAYMENT_GATEWAYS_UNAVAILABLE');
    }

    public function test_razorpay_order_payments_reconciliation_handles_captured_failed_pending_and_malformed(): void
    {
        $razorpay = app(RazorpayGatewayAdapter::class);
        $payment = SubscriptionPayment::create([
            'business_id' => 'BIZ-GW',
            'plan_id' => $this->plan->id,
            'payment_type' => SubscriptionPayment::TYPE_PUBLIC_PURCHASE,
            'amount_paise' => 19900,
            'currency' => 'INR',
            'gateway_provider' => PaymentGatewayConfig::PROVIDER_RAZORPAY,
            'idempotency_key' => 'idem-rzp-rec-1',
            'status' => SubscriptionPayment::STATUS_INITIATED,
        ]);
        $attempt = SubscriptionPaymentAttempt::create([
            'subscription_payment_id' => (string) $payment->id,
            'business_id' => 'BIZ-GW',
            'attempt_number' => 1,
            'gateway_provider' => PaymentGatewayConfig::PROVIDER_RAZORPAY,
            'attempt_status' => SubscriptionPaymentAttempt::STATUS_INITIATED,
            'gateway_idempotency_key' => "{$payment->id}:attempt:1:RAZORPAY",
            'external_order_id' => 'order_RZP_TEST_1',
        ]);

        // 1. Captured payment resolves actual pay_... payment ID
        $this->freshHttpFake([
            'https://api.razorpay.com/v1/orders/order_RZP_TEST_1/payments' => Http::response([
                'entity' => 'collection',
                'count' => 1,
                'items' => [[
                    'id' => 'pay_RZP_CAPTURED_1',
                    'order_id' => 'order_RZP_TEST_1',
                    'amount' => 19900,
                    'currency' => 'INR',
                    'status' => 'captured',
                ]],
            ], 200),
        ]);
        $cap = $razorpay->fetchTransactionStatus($payment, $attempt);
        $this->assertSame(GatewayStatusResult::OUTCOME_PAID, $cap->outcome);
        $this->assertSame('pay_RZP_CAPTURED_1', $cap->externalTransactionId);

        // 2. Customer-declined payment maps to CUSTOMER_DECLINED
        $this->freshHttpFake([
            'https://api.razorpay.com/v1/orders/order_RZP_TEST_1/payments' => Http::response([
                'entity' => 'collection',
                'count' => 1,
                'items' => [[
                    'id' => 'pay_RZP_FAIL_CUST',
                    'order_id' => 'order_RZP_TEST_1',
                    'status' => 'failed',
                    'error_source' => 'customer',
                    'error_code' => 'BAD_REQUEST_ERROR',
                    'error_reason' => 'insufficient_funds',
                    'error_description' => 'Insufficient balance in account',
                ]],
            ], 200),
        ]);
        $custDecline = $razorpay->fetchTransactionStatus($payment, $attempt);
        $this->assertSame(GatewayStatusResult::OUTCOME_CUSTOMER_DECLINED, $custDecline->outcome);
        $this->assertSame('pay_RZP_FAIL_CUST', $custDecline->externalTransactionId);

        // 3. Technical failure maps to OUTCOME_FAILED
        $this->freshHttpFake([
            'https://api.razorpay.com/v1/orders/order_RZP_TEST_1/payments' => Http::response([
                'entity' => 'collection',
                'count' => 1,
                'items' => [[
                    'id' => 'pay_RZP_FAIL_TECH',
                    'order_id' => 'order_RZP_TEST_1',
                    'status' => 'failed',
                    'error_source' => 'bank',
                    'error_code' => 'GATEWAY_ERROR',
                    'error_reason' => 'issuer_timeout',
                ]],
            ], 200),
        ]);
        $techFail = $razorpay->fetchTransactionStatus($payment, $attempt);
        $this->assertSame(GatewayStatusResult::OUTCOME_FAILED, $techFail->outcome);
        $this->assertSame(SubscriptionPaymentAttempt::FAILURE_GATEWAY_TECHNICAL_ERROR, $techFail->failureClassification);

        // 4. Authorized (uncaptured) -> PENDING_UNKNOWN
        $this->freshHttpFake([
            'https://api.razorpay.com/v1/orders/order_RZP_TEST_1/payments' => Http::response([
                'entity' => 'collection',
                'count' => 1,
                'items' => [[
                    'id' => 'pay_RZP_AUTH_1',
                    'order_id' => 'order_RZP_TEST_1',
                    'status' => 'authorized',
                ]],
            ], 200),
        ]);
        $pending = $razorpay->fetchTransactionStatus($payment, $attempt);
        $this->assertSame(GatewayStatusResult::OUTCOME_PENDING_UNKNOWN, $pending->outcome);

        // 5. Malformed response -> fails safely as PENDING_UNKNOWN
        $this->freshHttpFake([
            'https://api.razorpay.com/v1/orders/order_RZP_TEST_1/payments' => Http::response(['unexpected' => true], 200),
        ]);
        $malformed = $razorpay->fetchTransactionStatus($payment, $attempt);
        $this->assertSame(GatewayStatusResult::OUTCOME_PENDING_UNKNOWN, $malformed->outcome);
        $this->assertSame('RAZORPAY_MALFORMED_RESPONSE', $malformed->errorCode);

        // Reconciling via API endpoint still succeeds even after Razorpay is disabled for new checkouts
        Sanctum::actingAs($this->admin);
        $this->putJson('/api/v1/superuser/payment-gateways/RAZORPAY', ['is_enabled' => false])->assertStatus(200);

        $this->freshHttpFake([
            'https://api.razorpay.com/v1/orders/order_RZP_TEST_1/payments' => Http::response([
                'entity' => 'collection',
                'count' => 1,
                'items' => [[
                    'id' => 'pay_RZP_AFTER_DISABLE',
                    'order_id' => 'order_RZP_TEST_1',
                    'amount' => 19900,
                    'currency' => 'INR',
                    'status' => 'captured',
                ]],
            ], 200),
        ]);
        Sanctum::actingAs($this->owner);
        $this->getJson("/api/v1/subscriptions/payments/{$payment->id}?business_id=BIZ-GW&reconcile=1")
            ->assertStatus(200)
            ->assertJsonPath('data.payment.status', SubscriptionPayment::STATUS_VERIFIED)
            ->assertJsonPath('data.payment.payment_reference', 'pay_RZP_AFTER_DISABLE');
    }

    public function test_primary_outage_falls_back_to_razorpay_while_customer_decline_does_not(): void
    {
        PaymentGatewayConfig::create([
            'provider' => PaymentGatewayConfig::PROVIDER_PAYTM,
            'display_name' => 'Paytm',
            'is_enabled' => true,
            'priority' => 1,
            'mode' => 'SANDBOX',
        ]);

        $this->bindTestPrimaryAdapter(
            fn () => new GatewayOrderResult(
                succeeded: false,
                externalOrderId: 'ORDER_STUB_OUTAGE',
                failureClassification: SubscriptionPaymentAttempt::FAILURE_GATEWAY_OUTAGE,
                errorCode: 'STUB_503',
                errorMessage: 'Primary gateway unavailable',
            )
        );
        $this->freshHttpFake([
            'https://api.razorpay.com/v1/orders' => Http::response(['id' => 'order_RZP_FB_1', 'status' => 'created'], 200),
        ]);

        Sanctum::actingAs($this->owner);
        $res = $this->postJson('/api/v1/subscriptions/purchases', [
            'business_id' => 'BIZ-GW',
            'plan_id' => $this->plan->id,
            'idempotency_key' => 'idem-fallback-1',
        ])->assertStatus(201);

        $res->assertJsonPath('data.fallback_used', true)
            ->assertJsonPath('data.checkout.gateway', PaymentGatewayConfig::PROVIDER_RAZORPAY)
            ->assertJsonPath('data.checkout.order_id', 'order_RZP_FB_1')
            ->assertJsonPath('data.payment.gateway_provider', PaymentGatewayConfig::PROVIDER_RAZORPAY);

        $paymentId = $res->json('data.payment.id');
        $attempts = SubscriptionPaymentAttempt::where('subscription_payment_id', $paymentId)->orderBy('attempt_number')->get();
        $this->assertCount(2, $attempts);
        $this->assertSame(SubscriptionPaymentAttempt::STATUS_TECHNICAL_FAILURE, $attempts[0]->attempt_status);
        $this->assertSame((string) $attempts[0]->id, (string) $attempts[1]->fallback_from_attempt_id);

        // Duplicate checkout request with same idempotency_key replays without hitting Razorpay again
        $replay = $this->postJson('/api/v1/subscriptions/purchases', [
            'business_id' => 'BIZ-GW',
            'plan_id' => $this->plan->id,
            'idempotency_key' => 'idem-fallback-1',
        ])->assertStatus(200);
        $replay->assertJsonPath('data.idempotent_replay', true)
            ->assertJsonPath('data.checkout.order_id', 'order_RZP_FB_1');

        // Signed Razorpay webhook verifies fallback payment and activates entitlement
        $rzpBody = json_encode([
            'event' => 'payment.captured',
            'payload' => [
                'payment' => [
                    'entity' => [
                        'id' => 'pay_RZP_9001',
                        'order_id' => 'order_RZP_FB_1',
                        'amount' => 19900,
                        'currency' => 'INR',
                        'status' => 'captured',
                        'notes' => ['subscription_payment_id' => $paymentId],
                    ],
                ],
            ],
        ], JSON_THROW_ON_ERROR);

        $this->call('POST', '/api/v1/webhooks/payments/razorpay', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_RAZORPAY_SIGNATURE' => 'bad-sig',
        ], $rzpBody)->assertStatus(401)->assertJsonPath('code', 'INVALID_WEBHOOK_SIGNATURE');

        $this->call('POST', '/api/v1/webhooks/payments/razorpay', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_RAZORPAY_SIGNATURE' => hash_hmac('sha256', $rzpBody, 'RZP_WH_SEC'),
        ], $rzpBody)->assertStatus(200)
            ->assertJsonPath('data.processed', true)
            ->assertJsonPath('data.payment_status', SubscriptionPayment::STATUS_VERIFIED);

        // Customer decline on primary must NEVER fall back to Razorpay
        $this->bindTestPrimaryAdapter(
            fn () => new GatewayOrderResult(
                succeeded: false,
                externalOrderId: 'ORDER_STUB_DECLINE',
                failureClassification: SubscriptionPaymentAttempt::FAILURE_CUSTOMER_DECLINED,
                errorCode: '227',
                errorMessage: 'Insufficient balance',
            )
        );
        $this->freshHttpFake([
            'https://api.razorpay.com/*' => fn () => $this->fail('Razorpay must not be called after customer decline.'),
        ]);

        $this->postJson('/api/v1/subscriptions/purchases', [
            'business_id' => 'BIZ-GW',
            'plan_id' => $this->plan->id,
            'idempotency_key' => 'idem-decline-1',
        ])->assertStatus(402)->assertJsonPath('code', 'PAYMENT_CUSTOMER_DECLINED');

        $declinedPayment = SubscriptionPayment::where('idempotency_key', 'idem-decline-1')->firstOrFail();
        $this->assertSame(SubscriptionPayment::STATUS_FAILED, $declinedPayment->status);
        $this->assertNull($declinedPayment->business_subscription_id);
        $this->assertCount(1, $declinedPayment->attempts);
    }

    public function test_primary_timeout_reconciles_before_any_fallback_or_second_charge(): void
    {
        PaymentGatewayConfig::create([
            'provider' => PaymentGatewayConfig::PROVIDER_PAYTM,
            'display_name' => 'Paytm',
            'is_enabled' => true,
            'priority' => 1,
            'mode' => 'SANDBOX',
        ]);

        // Case 1: Timeout -> primary reconciliation returns PENDING_UNKNOWN -> NO Razorpay charge created!
        $reconcileOutcome = GatewayStatusResult::OUTCOME_PENDING_UNKNOWN;
        $this->bindTestPrimaryAdapter(
            fn (SubscriptionPayment $p) => new GatewayOrderResult(
                succeeded: false,
                externalOrderId: 'ORDER_TMO_1',
                failureClassification: SubscriptionPaymentAttempt::FAILURE_GATEWAY_TIMEOUT,
                errorCode: 'STUB_TIMEOUT',
                errorMessage: 'Primary timeout',
                isAmbiguous: true,
            ),
            function (SubscriptionPayment $p, SubscriptionPaymentAttempt $a) use (&$reconcileOutcome): GatewayStatusResult {
                return match ($reconcileOutcome) {
                    GatewayStatusResult::OUTCOME_PAID => new GatewayStatusResult(
                        outcome: GatewayStatusResult::OUTCOME_PAID,
                        externalOrderId: $a->external_order_id,
                        externalTransactionId: 'PRIMARY_RECONCILED_999',
                        amountPaise: 19900,
                        currency: 'INR',
                    ),
                    GatewayStatusResult::OUTCOME_FAILED => new GatewayStatusResult(
                        outcome: GatewayStatusResult::OUTCOME_FAILED,
                        externalOrderId: $a->external_order_id,
                        failureClassification: SubscriptionPaymentAttempt::FAILURE_GATEWAY_TECHNICAL_ERROR,
                        errorCode: 'PRIMARY_FAILED',
                        errorMessage: 'Order not created on primary gateway',
                    ),
                    default => new GatewayStatusResult(
                        outcome: GatewayStatusResult::OUTCOME_PENDING_UNKNOWN,
                        externalOrderId: $a->external_order_id,
                        errorCode: 'PENDING',
                        errorMessage: 'Primary txn pending',
                    ),
                };
            }
        );

        $this->freshHttpFake([
            'https://api.razorpay.com/*' => fn () => $this->fail('Razorpay must NOT be charged while primary outcome is unknown.'),
        ]);

        Sanctum::actingAs($this->owner);
        $pendingRes = $this->postJson('/api/v1/subscriptions/purchases', [
            'business_id' => 'BIZ-GW',
            'plan_id' => $this->plan->id,
            'idempotency_key' => 'idem-timeout-pending',
        ])->assertStatus(409)->assertJsonPath('code', 'GATEWAY_RECONCILIATION_PENDING');

        $pendingPaymentId = $pendingRes->json('errors.payment_id');
        $this->assertSame(SubscriptionPayment::STATUS_INITIATED, SubscriptionPayment::find($pendingPaymentId)?->status);

        // Primary reconciliation confirms PAID -> verified & activated without Razorpay!
        $reconcileOutcome = GatewayStatusResult::OUTCOME_PAID;
        $this->getJson("/api/v1/subscriptions/payments/{$pendingPaymentId}?business_id=BIZ-GW&reconcile=1")
            ->assertStatus(200)
            ->assertJsonPath('data.payment.status', SubscriptionPayment::STATUS_VERIFIED)
            ->assertJsonPath('data.subscription.status', BusinessSubscription::STATUS_ACTIVE);

        // Case 2: Timeout -> primary reconciliation confirms FAILED -> safe fallback to Razorpay
        $reconcileOutcome = GatewayStatusResult::OUTCOME_FAILED;
        $this->freshHttpFake([
            'https://api.razorpay.com/v1/orders' => Http::response(['id' => 'order_RZP_AFTER_RECON', 'status' => 'created'], 200),
        ]);

        $this->postJson('/api/v1/subscriptions/purchases', [
            'business_id' => 'BIZ-GW',
            'plan_id' => $this->plan->id,
            'idempotency_key' => 'idem-timeout-failed',
        ])->assertStatus(201)->assertJsonPath('data.checkout.order_id', 'order_RZP_AFTER_RECON');
    }

    public function test_webhook_signature_ownership_amount_missing_order_id_and_replay_idempotency(): void
    {
        $this->freshHttpFake([
            'https://api.razorpay.com/v1/orders' => Http::response(['id' => 'order_RZP_WH_1', 'status' => 'created'], 200),
        ]);

        Sanctum::actingAs($this->owner);
        $init = $this->postJson('/api/v1/subscriptions/purchases', [
            'business_id' => 'BIZ-GW',
            'plan_id' => $this->plan->id,
            'idempotency_key' => 'idem-wh-1',
        ])->assertStatus(201);

        $orderId = $init->json('data.checkout.order_id');
        $paymentId = $init->json('data.payment.id');

        // 0. Webhook missing external order ID rejected even when subscription_payment_id note is present
        $missingOrderPayload = json_encode([
            'event' => 'payment.captured',
            'payload' => ['payment' => ['entity' => [
                'id' => 'pay_NO_ORDER',
                'amount' => 19900,
                'currency' => 'INR',
                'status' => 'captured',
                'notes' => ['subscription_payment_id' => $paymentId],
            ]]],
        ], JSON_THROW_ON_ERROR);
        $this->call('POST', '/api/v1/webhooks/payments/razorpay', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_RAZORPAY_SIGNATURE' => hash_hmac('sha256', $missingOrderPayload, 'RZP_WH_SEC'),
        ], $missingOrderPayload)->assertStatus(422)->assertJsonPath('code', 'WEBHOOK_ORDER_ID_REQUIRED');

        // 1. Invalid signature rejected
        $validPayload = json_encode([
            'event' => 'payment.captured',
            'payload' => ['payment' => ['entity' => [
                'id' => 'pay_RZP_WH_1',
                'order_id' => $orderId,
                'amount' => 19900,
                'currency' => 'INR',
                'status' => 'captured',
                'notes' => ['subscription_payment_id' => $paymentId],
            ]]],
        ], JSON_THROW_ON_ERROR);

        $this->call('POST', '/api/v1/webhooks/payments/razorpay', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_RAZORPAY_SIGNATURE' => 'tampered-sig',
        ], $validPayload)->assertStatus(401)->assertJsonPath('code', 'INVALID_WEBHOOK_SIGNATURE');

        // 2. Tampered amount rejected even when signed with webhook secret
        $wrongAmountPayload = json_encode([
            'event' => 'payment.captured',
            'payload' => ['payment' => ['entity' => [
                'id' => 'pay_RZP_WH_1',
                'order_id' => $orderId,
                'amount' => 100,
                'currency' => 'INR',
                'status' => 'captured',
                'notes' => ['subscription_payment_id' => $paymentId],
            ]]],
        ], JSON_THROW_ON_ERROR);
        $this->call('POST', '/api/v1/webhooks/payments/razorpay', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_RAZORPAY_SIGNATURE' => hash_hmac('sha256', $wrongAmountPayload, 'RZP_WH_SEC'),
        ], $wrongAmountPayload)->assertStatus(422)->assertJsonPath('code', 'WEBHOOK_AMOUNT_MISMATCH');

        // 3. Valid signed webhook verifies & activates entitlement
        $validSig = hash_hmac('sha256', $validPayload, 'RZP_WH_SEC');
        $this->call('POST', '/api/v1/webhooks/payments/razorpay', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_RAZORPAY_SIGNATURE' => $validSig,
        ], $validPayload)->assertStatus(200)
            ->assertJsonPath('data.processed', true)
            ->assertJsonPath('data.payment_status', SubscriptionPayment::STATUS_VERIFIED);

        // 4. Duplicate/replayed notification is idempotent & does not create a second subscription
        $this->call('POST', '/api/v1/webhooks/payments/razorpay', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_RAZORPAY_SIGNATURE' => $validSig,
        ], $validPayload)->assertStatus(200)
            ->assertJsonPath('data.idempotent_replay', true);

        $this->assertSame(1, BusinessSubscription::where('business_id', 'BIZ-GW')->count());
        $this->assertGreaterThanOrEqual(2, SubscriptionPaymentEvent::where('payment_id', $paymentId)->count());
    }

    /**
     * Setup helper: creates a checkout where Attempt #1 (PAYTM) fails technically with an
     * external order ID and triggers fallback Attempt #2 (RAZORPAY, INITIATED).
     *
     * @return array{payment_id: string, primary_order_id: string, fallback_order_id: string}
     */
    private function initiatePrimaryFallbackPair(string $idempotencyKey, string $primaryOrderId, string $fallbackOrderId): array
    {
        PaymentGatewayConfig::updateOrCreate(
            ['provider' => PaymentGatewayConfig::PROVIDER_PAYTM],
            ['display_name' => 'Paytm', 'is_enabled' => true, 'priority' => 1, 'mode' => 'SANDBOX']
        );

        $this->bindTestPrimaryAdapter(
            createOrderFn: fn () => new GatewayOrderResult(
                succeeded: false,
                externalOrderId: $primaryOrderId,
                failureClassification: SubscriptionPaymentAttempt::FAILURE_GATEWAY_OUTAGE,
                errorCode: 'PTM_503',
                errorMessage: 'Paytm temporary outage',
            ),
            verifyWebhookFn: function (string $rawBody, array $headers): bool {
                $sig = '';
                foreach ($headers as $k => $v) {
                    if (strtolower((string) $k) === 'x-paytm-signature') {
                        $sig = is_array($v) ? (string) ($v[0] ?? '') : (string) $v;
                        break;
                    }
                }

                return $sig !== '' && hash_equals(hash_hmac('sha256', $rawBody, 'PTM_WH_SEC'), $sig);
            },
            parseWebhookFn: function (array $payload): GatewayWebhookEvent {
                $rawStatus = strtoupper((string) ($payload['status'] ?? ''));
                $status = match ($rawStatus) {
                    'TXN_SUCCESS' => GatewayWebhookEvent::STATUS_VERIFIED,
                    'TXN_FAILURE' => GatewayWebhookEvent::STATUS_FAILED,
                    default => GatewayWebhookEvent::STATUS_PENDING,
                };

                return new GatewayWebhookEvent(
                    provider: PaymentGatewayConfig::PROVIDER_PAYTM,
                    status: $status,
                    externalOrderId: isset($payload['orderId']) ? (string) $payload['orderId'] : null,
                    externalTransactionId: isset($payload['txnId']) ? (string) $payload['txnId'] : null,
                    paymentId: isset($payload['subscription_payment_id']) ? (string) $payload['subscription_payment_id'] : null,
                    amountPaise: isset($payload['amount_paise']) ? (int) $payload['amount_paise'] : null,
                    currency: (string) ($payload['currency'] ?? 'INR'),
                    failureClassification: $status === GatewayWebhookEvent::STATUS_FAILED
                        ? (string) ($payload['failure_classification'] ?? SubscriptionPaymentAttempt::FAILURE_GATEWAY_TECHNICAL_ERROR)
                        : null,
                    failureReason: isset($payload['resultMsg']) ? (string) $payload['resultMsg'] : null,
                    rawPayload: $payload,
                );
            }
        );

        $this->freshHttpFake([
            'https://api.razorpay.com/v1/orders' => Http::response(['id' => $fallbackOrderId, 'status' => 'created'], 200),
        ]);

        Sanctum::actingAs($this->owner);
        $res = $this->postJson('/api/v1/subscriptions/purchases', [
            'business_id' => 'BIZ-GW',
            'plan_id' => $this->plan->id,
            'idempotency_key' => $idempotencyKey,
        ])->assertStatus(201);

        $res->assertJsonPath('data.fallback_used', true)
            ->assertJsonPath('data.checkout.order_id', $fallbackOrderId);

        return [
            'payment_id' => (string) $res->json('data.payment.id'),
            'primary_order_id' => $primaryOrderId,
            'fallback_order_id' => $fallbackOrderId,
        ];
    }

    private function postSignedPaytmWebhook(array $payload, array $extraHeaders = []): TestResponse
    {
        $raw = json_encode($payload, JSON_THROW_ON_ERROR);

        return $this->call('POST', '/api/v1/webhooks/payments/paytm', [], [], [], array_merge([
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_PAYTM_SIGNATURE' => hash_hmac('sha256', $raw, 'PTM_WH_SEC'),
        ], $extraHeaders), $raw);
    }

    private function postSignedRazorpayWebhook(array $payload, array $extraHeaders = []): TestResponse
    {
        $raw = json_encode($payload, JSON_THROW_ON_ERROR);

        return $this->call('POST', '/api/v1/webhooks/payments/razorpay', [], [], [], array_merge([
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_RAZORPAY_SIGNATURE' => hash_hmac('sha256', $raw, 'RZP_WH_SEC'),
        ], $extraHeaders), $raw);
    }

    public function test_superseded_primary_failure_webhook_does_not_fail_payment_and_fallback_capture_succeeds(): void
    {
        $ctx = $this->initiatePrimaryFallbackPair('idem-cross-a1', 'ORDER_PTM_A1', 'order_RZP_A2');
        $paymentId = $ctx['payment_id'];

        // Attempt #1 delivers a delayed customer-decline/failure webhook while Attempt #2 is viable
        $this->postSignedPaytmWebhook([
            'orderId' => $ctx['primary_order_id'],
            'txnId' => 'PTM_FAIL_TXN_1',
            'subscription_payment_id' => $paymentId,
            'amount_paise' => 19900,
            'currency' => 'INR',
            'status' => 'TXN_FAILURE',
            'failure_classification' => SubscriptionPaymentAttempt::FAILURE_CUSTOMER_DECLINED,
            'resultMsg' => 'Delayed primary failure callback',
        ])->assertStatus(200)
            ->assertJsonPath('data.processed', false)
            ->assertJsonPath('data.payment_status', SubscriptionPayment::STATUS_INITIATED);

        $payment = SubscriptionPayment::findOrFail($paymentId);
        $this->assertSame(SubscriptionPayment::STATUS_INITIATED, $payment->status);
        $this->assertNull($payment->business_subscription_id);

        $attempt1 = SubscriptionPaymentAttempt::where('subscription_payment_id', $paymentId)
            ->where('attempt_number', 1)
            ->firstOrFail();
        $this->assertSame(SubscriptionPaymentAttempt::STATUS_CUSTOMER_DECLINED, $attempt1->attempt_status);
        $this->assertSame(SubscriptionPaymentAttempt::FAILURE_CUSTOMER_DECLINED, $attempt1->failure_classification);
        $this->assertSame('PTM_FAIL_TXN_1', $attempt1->external_transaction_id);

        $auditEvent = SubscriptionPaymentEvent::where('payment_id', $paymentId)
            ->where('external_reference', 'PTM_FAIL_TXN_1')
            ->first();
        $this->assertNotNull($auditEvent);
        $this->assertSame(SubscriptionPayment::STATUS_INITIATED, $auditEvent->to_status);

        // Attempt #2 capture subsequently arrives and succeeds with exactly one entitlement
        $this->postSignedRazorpayWebhook([
            'event' => 'payment.captured',
            'payload' => [
                'payment' => [
                    'entity' => [
                        'id' => 'pay_RZP_A2_OK',
                        'order_id' => $ctx['fallback_order_id'],
                        'amount' => 19900,
                        'currency' => 'INR',
                        'status' => 'captured',
                        'notes' => ['subscription_payment_id' => $paymentId],
                    ],
                ],
            ],
        ])->assertStatus(200)
            ->assertJsonPath('data.processed', true)
            ->assertJsonPath('data.payment_status', SubscriptionPayment::STATUS_VERIFIED);

        $this->assertSame(1, BusinessSubscription::where('business_id', 'BIZ-GW')->count());
        $freshPayment = $payment->fresh();
        $this->assertSame(SubscriptionPayment::STATUS_VERIFIED, $freshPayment->status);
        $this->assertSame('pay_RZP_A2_OK', $freshPayment->payment_reference);
    }

    public function test_superseded_primary_late_failure_after_fallback_verified_does_not_downgrade(): void
    {
        $ctx = $this->initiatePrimaryFallbackPair('idem-cross-b1', 'ORDER_PTM_B1', 'order_RZP_B2');
        $paymentId = $ctx['payment_id'];

        $this->postSignedRazorpayWebhook([
            'event' => 'payment.captured',
            'payload' => [
                'payment' => [
                    'entity' => [
                        'id' => 'pay_RZP_B2_WIN',
                        'order_id' => $ctx['fallback_order_id'],
                        'amount' => 19900,
                        'currency' => 'INR',
                        'status' => 'captured',
                        'notes' => ['subscription_payment_id' => $paymentId],
                    ],
                ],
            ],
        ])->assertStatus(200)
            ->assertJsonPath('data.payment_status', SubscriptionPayment::STATUS_VERIFIED);

        // Late failure arrives on Attempt #1 after payment & entitlement are already VERIFIED
        $this->postSignedPaytmWebhook([
            'orderId' => $ctx['primary_order_id'],
            'txnId' => 'PTM_LATE_FAIL_B1',
            'subscription_payment_id' => $paymentId,
            'amount_paise' => 19900,
            'currency' => 'INR',
            'status' => 'TXN_FAILURE',
            'resultMsg' => 'Late timeout failure after Razorpay settled',
        ])->assertStatus(200)
            ->assertJsonPath('data.processed', false)
            ->assertJsonPath('data.payment_status', SubscriptionPayment::STATUS_VERIFIED);

        $payment = SubscriptionPayment::findOrFail($paymentId);
        $this->assertSame(SubscriptionPayment::STATUS_VERIFIED, $payment->status);
        $this->assertSame('pay_RZP_B2_WIN', $payment->payment_reference);
        $this->assertSame(PaymentGatewayConfig::PROVIDER_RAZORPAY, $payment->gateway_provider);
        $this->assertSame(1, BusinessSubscription::where('business_id', 'BIZ-GW')->count());
        $this->assertSame(BusinessSubscription::STATUS_ACTIVE, $payment->subscription->status);
    }

    public function test_genuine_older_attempt_capture_succeeds_once_and_conflicting_captures_preserve_evidence(): void
    {
        // Direction 1: Attempt #1 genuine capture wins while Attempt #2 is pending; later Attempt #2 capture becomes conflict
        $ctx = $this->initiatePrimaryFallbackPair('idem-cross-c1', 'ORDER_PTM_C1', 'order_RZP_C2');
        $paymentId = $ctx['payment_id'];

        $this->postSignedPaytmWebhook([
            'orderId' => $ctx['primary_order_id'],
            'txnId' => 'PTM_GENUINE_C1',
            'subscription_payment_id' => $paymentId,
            'amount_paise' => 19900,
            'currency' => 'INR',
            'status' => 'TXN_SUCCESS',
        ])->assertStatus(200)
            ->assertJsonPath('data.processed', true)
            ->assertJsonPath('data.payment_status', SubscriptionPayment::STATUS_VERIFIED);

        $payment = SubscriptionPayment::findOrFail($paymentId);
        $this->assertSame(PaymentGatewayConfig::PROVIDER_PAYTM, $payment->gateway_provider);
        $this->assertSame('PTM_GENUINE_C1', $payment->payment_reference);
        $this->assertSame(1, BusinessSubscription::where('business_id', 'BIZ-GW')->count());

        // Later Attempt #2 also succeeds -> must NOT create 2nd entitlement or overwrite PTM_GENUINE_C1; preserves evidence
        $this->postSignedRazorpayWebhook([
            'event' => 'payment.captured',
            'payload' => [
                'payment' => [
                    'entity' => [
                        'id' => 'pay_RZP_CONFLICT_C2',
                        'order_id' => $ctx['fallback_order_id'],
                        'amount' => 19900,
                        'currency' => 'INR',
                        'status' => 'captured',
                        'notes' => ['subscription_payment_id' => $paymentId],
                    ],
                ],
            ],
        ])->assertStatus(409)
            ->assertJsonPath('code', 'WEBHOOK_CONFLICT_ALREADY_VERIFIED')
            ->assertJsonPath('errors.manual_reconciliation_required', true)
            ->assertJsonPath('errors.winning_payment_reference', 'PTM_GENUINE_C1')
            ->assertJsonPath('errors.conflicting_transaction_id', 'pay_RZP_CONFLICT_C2');

        $this->assertSame(1, BusinessSubscription::where('business_id', 'BIZ-GW')->count());
        $freshPayment = $payment->fresh();
        $this->assertSame('PTM_GENUINE_C1', $freshPayment->payment_reference);
        $this->assertSame(PaymentGatewayConfig::PROVIDER_PAYTM, $freshPayment->gateway_provider);

        $attempt2 = SubscriptionPaymentAttempt::where('subscription_payment_id', $paymentId)
            ->where('attempt_number', 2)
            ->firstOrFail();
        $this->assertSame(SubscriptionPaymentAttempt::STATUS_RECONCILING, $attempt2->attempt_status);
        $this->assertTrue($attempt2->is_ambiguous);
        $this->assertSame('pay_RZP_CONFLICT_C2', $attempt2->external_transaction_id);
        $this->assertCount(1, $attempt2->gateway_response_payload['conflicting_captures'] ?? []);

        $this->assertSame(1, SubscriptionAuditLog::where('payment_id', $paymentId)
            ->where('event_type', 'PAYMENT_CAPTURE_CONFLICT_DETECTED')
            ->count());
        $this->assertNotNull(SubscriptionPaymentEvent::where('payment_id', $paymentId)
            ->where('external_reference', 'pay_RZP_CONFLICT_C2')
            ->first());

        // Direction 2: Attempt #2 captures first, then Attempt #1 late capture arrives -> conflict + evidence preserved
        $ctx2 = $this->initiatePrimaryFallbackPair('idem-cross-d1', 'ORDER_PTM_D1', 'order_RZP_D2');
        $paymentId2 = $ctx2['payment_id'];

        $this->postSignedRazorpayWebhook([
            'event' => 'payment.captured',
            'payload' => [
                'payment' => [
                    'entity' => [
                        'id' => 'pay_RZP_FIRST_D2',
                        'order_id' => $ctx2['fallback_order_id'],
                        'amount' => 19900,
                        'currency' => 'INR',
                        'status' => 'captured',
                        'notes' => ['subscription_payment_id' => $paymentId2],
                    ],
                ],
            ],
        ])->assertStatus(200);

        $this->postSignedPaytmWebhook([
            'orderId' => $ctx2['primary_order_id'],
            'txnId' => 'PTM_CONFLICT_D1',
            'subscription_payment_id' => $paymentId2,
            'amount_paise' => 19900,
            'currency' => 'INR',
            'status' => 'TXN_SUCCESS',
        ])->assertStatus(409)
            ->assertJsonPath('code', 'WEBHOOK_CONFLICT_ALREADY_VERIFIED')
            ->assertJsonPath('errors.manual_reconciliation_required', true);

        $attempt1D = SubscriptionPaymentAttempt::where('subscription_payment_id', $paymentId2)
            ->where('attempt_number', 1)
            ->firstOrFail();
        $this->assertSame(SubscriptionPaymentAttempt::STATUS_RECONCILING, $attempt1D->attempt_status);
        $this->assertSame('PTM_CONFLICT_D1', $attempt1D->external_transaction_id);
        $this->assertSame(2, BusinessSubscription::where('business_id', 'BIZ-GW')->count());
    }

    public function test_latest_viable_attempt_failure_webhook_still_fails_single_or_final_attempt(): void
    {
        $ctx = $this->initiatePrimaryFallbackPair('idem-cross-e1', 'ORDER_PTM_E1', 'order_RZP_E2');
        $paymentId = $ctx['payment_id'];

        // Attempt #2 IS the latest viable attempt; its failure webhook transitions parent payment to FAILED
        $this->postSignedRazorpayWebhook([
            'event' => 'payment.failed',
            'payload' => [
                'payment' => [
                    'entity' => [
                        'id' => 'pay_RZP_FAIL_E2',
                        'order_id' => $ctx['fallback_order_id'],
                        'amount' => 19900,
                        'currency' => 'INR',
                        'status' => 'failed',
                        'error_reason' => 'insufficient_funds_declined',
                    ],
                ],
            ],
        ])->assertStatus(200)
            ->assertJsonPath('data.processed', true)
            ->assertJsonPath('data.payment_status', SubscriptionPayment::STATUS_FAILED);

        $payment = SubscriptionPayment::findOrFail($paymentId);
        $this->assertSame(SubscriptionPayment::STATUS_FAILED, $payment->status);
        $this->assertNull($payment->business_subscription_id);
    }

    public function test_apply_status_result_late_failure_after_verified_preserves_entitlement_and_metadata(): void
    {
        $ctx = $this->initiatePrimaryFallbackPair('idem-rec-late-fail', 'ORDER_PTM_RF1', 'order_RZP_RF2');
        $paymentId = $ctx['payment_id'];

        $paytmBody = json_encode([
            'orderId' => $ctx['primary_order_id'],
            'txnId' => 'PTM_WIN_INFLIGHT_1',
            'subscription_payment_id' => $paymentId,
            'amount_paise' => 19900,
            'currency' => 'INR',
            'status' => 'TXN_SUCCESS',
        ], JSON_THROW_ON_ERROR);
        $paytmHeaders = [
            'x-paytm-signature' => hash_hmac('sha256', $paytmBody, 'PTM_WH_SEC'),
        ];

        $orchestrator = app(SubscriptionGatewayOrchestrator::class);

        // Simulate Attempt #1 capture webhook verifying parent payment WHILE Attempt #2 status check is in-flight over HTTP
        $this->freshHttpFake([
            "https://api.razorpay.com/v1/orders/{$ctx['fallback_order_id']}/payments" => function () use ($orchestrator, $paytmBody, $paytmHeaders, $ctx) {
                $orchestrator->handleWebhook('PAYTM', $paytmBody, $paytmHeaders);

                return Http::response([
                    'entity' => 'collection',
                    'count' => 1,
                    'items' => [[
                        'id' => 'pay_RZP_LATE_DECL_2',
                        'order_id' => $ctx['fallback_order_id'],
                        'status' => 'failed',
                        'error_source' => 'customer',
                        'error_code' => 'BAD_REQUEST_ERROR',
                        'error_reason' => 'insufficient_funds',
                        'error_description' => 'Insufficient balance on fallback attempt',
                    ]],
                ], 200);
            },
        ]);

        $result = $orchestrator->reconcilePayment(
            businessId: 'BIZ-GW',
            paymentId: $paymentId,
            actorType: SubscriptionAuditLog::ACTOR_SUPERUSER,
            actorId: 'ADMIN-GW',
        );

        $this->assertFalse($result['reconciled']);
        $this->assertSame(SubscriptionPayment::STATUS_VERIFIED, $result['status']);
        $this->assertSame(SubscriptionPayment::STATUS_VERIFIED, $result['payment']->status);
        $this->assertNotNull($result['subscription']);
        $this->assertSame(BusinessSubscription::STATUS_ACTIVE, $result['subscription']->status);

        $freshPayment = SubscriptionPayment::findOrFail($paymentId);
        $this->assertSame(SubscriptionPayment::STATUS_VERIFIED, $freshPayment->status);
        $this->assertSame('PTM_WIN_INFLIGHT_1', $freshPayment->payment_reference);
        $this->assertSame(PaymentGatewayConfig::PROVIDER_PAYTM, $freshPayment->gateway_provider);
        $this->assertSame(1, BusinessSubscription::where('business_id', 'BIZ-GW')->count());

        $attempt1 = SubscriptionPaymentAttempt::where('subscription_payment_id', $paymentId)
            ->where('attempt_number', 1)
            ->firstOrFail();
        $attempt2 = SubscriptionPaymentAttempt::where('subscription_payment_id', $paymentId)
            ->where('attempt_number', 2)
            ->firstOrFail();

        $this->assertSame(SubscriptionPaymentAttempt::STATUS_VERIFIED, $attempt1->attempt_status);
        $this->assertSame('PTM_WIN_INFLIGHT_1', $attempt1->external_transaction_id);
        $this->assertSame(SubscriptionPaymentAttempt::STATUS_CUSTOMER_DECLINED, $attempt2->attempt_status);
        $this->assertSame(SubscriptionPaymentAttempt::FAILURE_CUSTOMER_DECLINED, $attempt2->failure_classification);
        $this->assertSame('BAD_REQUEST_ERROR', $attempt2->error_code);

        $event = SubscriptionPaymentEvent::where('payment_id', $paymentId)
            ->where('reason', 'Ignored late failure reconciliation after payment was already verified')
            ->first();
        $this->assertNotNull($event);
        $this->assertSame(SubscriptionPayment::STATUS_VERIFIED, $event->from_status);
        $this->assertSame(SubscriptionPayment::STATUS_VERIFIED, $event->to_status);
    }

    public function test_apply_status_result_late_capture_after_terminal_non_verified_state_preserves_evidence_and_conflicts(): void
    {
        $orchestrator = app(SubscriptionGatewayOrchestrator::class);

        // 1. FAILED terminal state reached concurrently while reconciliation HTTP status check is in-flight
        $this->freshHttpFake([
            'https://api.razorpay.com/v1/orders' => Http::response(['id' => 'order_RZP_TERM_FAIL', 'status' => 'created'], 200),
        ]);
        $initFail = $orchestrator->initiateCheckout('BIZ-GW', $this->plan->id, 'OWNER-GW', 'idem-rec-term-fail');
        $failPaymentId = (string) $initFail['payment']->id;

        $failWebhookBody = json_encode([
            'event' => 'payment.failed',
            'payload' => ['payment' => ['entity' => [
                'id' => 'pay_RZP_FIRST_FAIL',
                'order_id' => 'order_RZP_TERM_FAIL',
                'amount' => 19900,
                'currency' => 'INR',
                'status' => 'failed',
                'error_reason' => 'declined_by_bank',
            ]]],
        ], JSON_THROW_ON_ERROR);
        $failWebhookHeaders = [
            'x-razorpay-signature' => hash_hmac('sha256', $failWebhookBody, 'RZP_WH_SEC'),
        ];

        $this->freshHttpFake([
            'https://api.razorpay.com/v1/orders/order_RZP_TERM_FAIL/payments' => function () use ($orchestrator, $failWebhookBody, $failWebhookHeaders) {
                $orchestrator->handleWebhook('RAZORPAY', $failWebhookBody, $failWebhookHeaders);

                return Http::response([
                    'entity' => 'collection',
                    'count' => 1,
                    'items' => [[
                        'id' => 'pay_RZP_LATE_CAP_TERM',
                        'order_id' => 'order_RZP_TERM_FAIL',
                        'amount' => 19900,
                        'currency' => 'INR',
                        'status' => 'captured',
                    ]],
                ], 200);
            },
        ]);

        try {
            $orchestrator->reconcilePayment('BIZ-GW', $failPaymentId, SubscriptionAuditLog::ACTOR_SUPERUSER, 'ADMIN-GW');
            $this->fail('Expected controlled 409 conflict when reconciling capture on FAILED payment.');
        } catch (SubscriptionException $e) {
            $this->assertSame('RECONCILIATION_CONFLICT_TERMINAL_STATE', $e->errorCode);
            $this->assertSame(409, $e->statusCode);
            $this->assertSame(SubscriptionPayment::STATUS_FAILED, $e->details['payment_status'] ?? null);
            $this->assertTrue($e->details['manual_reconciliation_required'] ?? false);
        }

        // Evidence must be committed (not rolled back) and NO entitlement created
        $this->assertSame(0, BusinessSubscription::where('business_id', 'BIZ-GW')->count());
        $failedPayment = SubscriptionPayment::findOrFail($failPaymentId);
        $this->assertSame(SubscriptionPayment::STATUS_FAILED, $failedPayment->status);
        $this->assertNull($failedPayment->business_subscription_id);

        $failAttempt = SubscriptionPaymentAttempt::where('subscription_payment_id', $failPaymentId)->firstOrFail();
        $this->assertTrue($failAttempt->is_ambiguous);
        $this->assertSame('RECONCILIATION_CONFLICT_TERMINAL_STATE', $failAttempt->error_code);
        $this->assertCount(1, $failAttempt->gateway_response_payload['late_captures'] ?? []);
        $this->assertSame('pay_RZP_LATE_CAP_TERM', $failAttempt->gateway_response_payload['late_captures'][0]['external_transaction_id'] ?? null);

        $this->assertSame(1, SubscriptionAuditLog::where('payment_id', $failPaymentId)
            ->where('event_type', 'PAYMENT_LATE_CAPTURE_ON_TERMINAL_STATE')
            ->count());
        $this->assertNotNull(SubscriptionPaymentEvent::where('payment_id', $failPaymentId)
            ->where('external_reference', 'pay_RZP_LATE_CAP_TERM')
            ->where('to_status', SubscriptionPayment::STATUS_FAILED)
            ->first());

        // 2. REFUNDED terminal state during in-flight reconciliation -> preserves late capture & audit, creates 0 entitlements
        $this->freshHttpFake([
            'https://api.razorpay.com/v1/orders' => Http::response(['id' => 'order_RZP_TERM_REF', 'status' => 'created'], 200),
        ]);
        $initRef = $orchestrator->initiateCheckout('BIZ-GW', $this->plan->id, 'OWNER-GW', 'idem-rec-term-ref');
        $refPaymentId = (string) $initRef['payment']->id;

        $this->freshHttpFake([
            'https://api.razorpay.com/v1/orders/order_RZP_TERM_REF/payments' => function () use ($refPaymentId) {
                SubscriptionPayment::where('id', $refPaymentId)->update([
                    'status' => SubscriptionPayment::STATUS_REFUNDED,
                    'refund_reference' => 'RFND_TERM_1',
                ]);

                return Http::response([
                    'entity' => 'collection',
                    'count' => 1,
                    'items' => [[
                        'id' => 'pay_RZP_LATE_CAP_REFUNDED',
                        'order_id' => 'order_RZP_TERM_REF',
                        'amount' => 19900,
                        'currency' => 'INR',
                        'status' => 'captured',
                    ]],
                ], 200);
            },
        ]);

        try {
            $orchestrator->reconcilePayment('BIZ-GW', $refPaymentId, SubscriptionAuditLog::ACTOR_SUPERUSER, 'ADMIN-GW');
            $this->fail('Expected controlled 409 conflict when reconciling capture on REFUNDED payment.');
        } catch (SubscriptionException $e) {
            $this->assertSame('RECONCILIATION_CONFLICT_TERMINAL_STATE', $e->errorCode);
            $this->assertSame(409, $e->statusCode);
            $this->assertSame(SubscriptionPayment::STATUS_REFUNDED, $e->details['payment_status'] ?? null);
        }

        $this->assertSame(0, BusinessSubscription::where('business_id', 'BIZ-GW')->count());
        $this->assertSame(SubscriptionPayment::STATUS_REFUNDED, SubscriptionPayment::findOrFail($refPaymentId)->status);
        $this->assertSame(1, SubscriptionAuditLog::where('payment_id', $refPaymentId)
            ->where('event_type', 'PAYMENT_LATE_CAPTURE_ON_TERMINAL_STATE')
            ->count());
        $this->assertNotNull(SubscriptionPaymentEvent::where('payment_id', $refPaymentId)
            ->where('external_reference', 'pay_RZP_LATE_CAP_REFUNDED')
            ->where('to_status', SubscriptionPayment::STATUS_REFUNDED)
            ->first());
    }

    public function test_reconciliation_rejects_missing_amount_missing_or_mismatched_currency_order_mismatch_and_foreign_ownership(): void
    {
        $orchestrator = app(SubscriptionGatewayOrchestrator::class);
        $razorpay = app(RazorpayGatewayAdapter::class);

        $this->freshHttpFake([
            'https://api.razorpay.com/v1/orders' => Http::response(['id' => 'order_RZP_VAL_1', 'status' => 'created'], 200),
        ]);
        $init = $orchestrator->initiateCheckout('BIZ-GW', $this->plan->id, 'OWNER-GW', 'idem-rec-val-1');
        $paymentId = (string) $init['payment']->id;
        $payment = SubscriptionPayment::findOrFail($paymentId);
        $attempt = SubscriptionPaymentAttempt::where('subscription_payment_id', $paymentId)->firstOrFail();

        // 1. Captured item missing amount -> rejected before entitlement creation
        $this->freshHttpFake([
            'https://api.razorpay.com/v1/orders/order_RZP_VAL_1/payments' => Http::response([
                'items' => [[
                    'id' => 'pay_VAL_NO_AMT',
                    'order_id' => 'order_RZP_VAL_1',
                    'currency' => 'INR',
                    'status' => 'captured',
                ]],
            ], 200),
        ]);
        try {
            $orchestrator->reconcilePayment('BIZ-GW', $paymentId, SubscriptionAuditLog::ACTOR_SUPERUSER, 'ADMIN-GW');
            $this->fail('Expected reconciliation to reject missing amount.');
        } catch (SubscriptionException $e) {
            $this->assertSame('RECONCILIATION_AMOUNT_MISMATCH', $e->errorCode);
            $this->assertSame(422, $e->statusCode);
        }
        $this->assertSame(0, BusinessSubscription::where('business_id', 'BIZ-GW')->count());

        // 2. Captured item missing currency -> adapter does not mask with $payment->currency; orchestrator rejects
        $this->freshHttpFake([
            'https://api.razorpay.com/v1/orders/order_RZP_VAL_1/payments' => Http::response([
                'items' => [[
                    'id' => 'pay_VAL_NO_CUR',
                    'order_id' => 'order_RZP_VAL_1',
                    'amount' => 19900,
                    'status' => 'captured',
                ]],
            ], 200),
        ]);
        $rawMissingCur = $razorpay->fetchTransactionStatus($payment, $attempt);
        $this->assertNull($rawMissingCur->currency);
        try {
            $orchestrator->reconcilePayment('BIZ-GW', $paymentId, SubscriptionAuditLog::ACTOR_SUPERUSER, 'ADMIN-GW');
            $this->fail('Expected reconciliation to reject missing currency.');
        } catch (SubscriptionException $e) {
            $this->assertSame('RECONCILIATION_CURRENCY_MISMATCH', $e->errorCode);
            $this->assertSame(422, $e->statusCode);
        }
        $this->assertSame(0, BusinessSubscription::where('business_id', 'BIZ-GW')->count());

        // 3. Captured item with mismatched currency (USD vs INR) -> rejected
        $this->freshHttpFake([
            'https://api.razorpay.com/v1/orders/order_RZP_VAL_1/payments' => Http::response([
                'items' => [[
                    'id' => 'pay_VAL_BAD_CUR',
                    'order_id' => 'order_RZP_VAL_1',
                    'amount' => 19900,
                    'currency' => 'USD',
                    'status' => 'captured',
                ]],
            ], 200),
        ]);
        try {
            $orchestrator->reconcilePayment('BIZ-GW', $paymentId, SubscriptionAuditLog::ACTOR_SUPERUSER, 'ADMIN-GW');
            $this->fail('Expected reconciliation to reject mismatched currency.');
        } catch (SubscriptionException $e) {
            $this->assertSame('RECONCILIATION_CURRENCY_MISMATCH', $e->errorCode);
            $this->assertSame(422, $e->statusCode);
        }
        $this->assertSame(0, BusinessSubscription::where('business_id', 'BIZ-GW')->count());

        // 4. Captured item missing order_id in response -> rejected with RECONCILIATION_ORDER_MISMATCH
        $this->freshHttpFake([
            'https://api.razorpay.com/v1/orders/order_RZP_VAL_1/payments' => Http::response([
                'items' => [[
                    'id' => 'pay_VAL_NO_ORDER',
                    'amount' => 19900,
                    'currency' => 'INR',
                    'status' => 'captured',
                ]],
            ], 200),
        ]);
        try {
            $orchestrator->reconcilePayment('BIZ-GW', $paymentId, SubscriptionAuditLog::ACTOR_SUPERUSER, 'ADMIN-GW');
            $this->fail('Expected reconciliation to reject missing external order ID on captured item.');
        } catch (SubscriptionException $e) {
            $this->assertSame('RECONCILIATION_ORDER_MISMATCH', $e->errorCode);
            $this->assertSame(422, $e->statusCode);
        }
        $this->assertSame(0, BusinessSubscription::where('business_id', 'BIZ-GW')->count());

        // 5. Captured item belonging to another subscription_payment_id in notes -> never trusted
        $this->freshHttpFake([
            'https://api.razorpay.com/v1/orders/order_RZP_VAL_1/payments' => Http::response([
                'items' => [[
                    'id' => 'pay_VAL_FOREIGN_NOTE',
                    'order_id' => 'order_RZP_VAL_1',
                    'amount' => 19900,
                    'currency' => 'INR',
                    'status' => 'captured',
                    'notes' => ['subscription_payment_id' => 'OTHER_PAYMENT_ID'],
                ]],
            ], 200),
        ]);
        $foreignRes = $orchestrator->reconcilePayment('BIZ-GW', $paymentId, SubscriptionAuditLog::ACTOR_SUPERUSER, 'ADMIN-GW');
        $this->assertFalse($foreignRes['reconciled']);
        $this->assertSame(SubscriptionPayment::STATUS_INITIATED, SubscriptionPayment::findOrFail($paymentId)->status);
        $this->assertSame(0, BusinessSubscription::where('business_id', 'BIZ-GW')->count());

        // 6. Primary adapter returning PAID with mismatched externalOrderId -> rejected
        PaymentGatewayConfig::updateOrCreate(
            ['provider' => PaymentGatewayConfig::PROVIDER_PAYTM],
            ['display_name' => 'Paytm', 'is_enabled' => true, 'priority' => 1, 'mode' => 'SANDBOX']
        );
        $this->bindTestPrimaryAdapter(
            createOrderFn: fn () => new GatewayOrderResult(
                succeeded: true,
                externalOrderId: 'ORDER_PTM_EXPECTED',
                checkoutPayload: ['gateway' => 'PAYTM', 'order_id' => 'ORDER_PTM_EXPECTED'],
            ),
            fetchStatusFn: fn () => new GatewayStatusResult(
                outcome: GatewayStatusResult::OUTCOME_PAID,
                externalOrderId: 'ORDER_PTM_DIFFERENT',
                externalTransactionId: 'PTM_TXN_WRONG_ORDER',
                amountPaise: 19900,
                currency: 'INR',
            )
        );
        $ptmInit = $orchestrator->initiateCheckout('BIZ-GW', $this->plan->id, 'OWNER-GW', 'idem-rec-order-mismatch');
        $ptmPaymentId = (string) $ptmInit['payment']->id;

        try {
            $orchestrator->reconcilePayment('BIZ-GW', $ptmPaymentId, SubscriptionAuditLog::ACTOR_SUPERUSER, 'ADMIN-GW');
            $this->fail('Expected reconciliation to reject mismatched external order ID.');
        } catch (SubscriptionException $e) {
            $this->assertSame('RECONCILIATION_ORDER_MISMATCH', $e->errorCode);
            $this->assertSame(422, $e->statusCode);
        }
        $this->assertSame(0, BusinessSubscription::where('business_id', 'BIZ-GW')->count());

        // 7. Valid matching Razorpay capture (case-insensitive currency 'inr') succeeds with 1 entitlement
        $this->freshHttpFake([
            'https://api.razorpay.com/v1/orders/order_RZP_VAL_1/payments' => Http::response([
                'items' => [[
                    'id' => 'pay_VAL_OK_1',
                    'order_id' => 'order_RZP_VAL_1',
                    'amount' => 19900,
                    'currency' => 'inr',
                    'status' => 'captured',
                    'notes' => ['subscription_payment_id' => $paymentId],
                ]],
            ], 200),
        ]);
        $ok = $orchestrator->reconcilePayment('BIZ-GW', $paymentId, SubscriptionAuditLog::ACTOR_SUPERUSER, 'ADMIN-GW');
        $this->assertTrue($ok['reconciled']);
        $this->assertSame(SubscriptionPayment::STATUS_VERIFIED, $ok['status']);
        $this->assertSame(1, BusinessSubscription::where('business_id', 'BIZ-GW')->count());
    }

    public function test_webhook_rejects_missing_amount_missing_currency_and_mismatched_currency_on_verified_while_allowing_ordinary_failure(): void
    {
        $paytmParser = app(PaytmGatewayAdapter::class);
        $missingCurEvent = $paytmParser->parseWebhookPayload([
            'orderId' => 'PTM_NO_CUR',
            'txnId' => 'TXN_NO_CUR',
            'status' => 'TXN_SUCCESS',
            'amount_paise' => 19900,
        ]);
        $this->assertNull($missingCurEvent->currency);

        $this->freshHttpFake([
            'https://api.razorpay.com/v1/orders' => Http::response(['id' => 'order_RZP_WH_VAL_1', 'status' => 'created'], 200),
        ]);
        Sanctum::actingAs($this->owner);
        $init = $this->postJson('/api/v1/subscriptions/purchases', [
            'business_id' => 'BIZ-GW',
            'plan_id' => $this->plan->id,
            'idempotency_key' => 'idem-wh-val-1',
        ])->assertStatus(201);
        $paymentId = (string) $init->json('data.payment.id');
        $orderId = (string) $init->json('data.checkout.order_id');

        // 1. VERIFIED webhook missing amount -> 422 WEBHOOK_AMOUNT_MISMATCH
        $this->postSignedRazorpayWebhook([
            'event' => 'payment.captured',
            'payload' => ['payment' => ['entity' => [
                'id' => 'pay_WH_NO_AMT',
                'order_id' => $orderId,
                'currency' => 'INR',
                'status' => 'captured',
                'notes' => ['subscription_payment_id' => $paymentId],
            ]]],
        ])->assertStatus(422)->assertJsonPath('code', 'WEBHOOK_AMOUNT_MISMATCH');

        // 2. VERIFIED webhook missing currency -> parser returns null, orchestrator rejects 422 WEBHOOK_CURRENCY_MISMATCH
        $this->postSignedRazorpayWebhook([
            'event' => 'payment.captured',
            'payload' => ['payment' => ['entity' => [
                'id' => 'pay_WH_NO_CUR',
                'order_id' => $orderId,
                'amount' => 19900,
                'status' => 'captured',
                'notes' => ['subscription_payment_id' => $paymentId],
            ]]],
        ])->assertStatus(422)->assertJsonPath('code', 'WEBHOOK_CURRENCY_MISMATCH');

        // 3. VERIFIED webhook mismatched currency (USD vs INR) -> 422 WEBHOOK_CURRENCY_MISMATCH
        $this->postSignedRazorpayWebhook([
            'event' => 'payment.captured',
            'payload' => ['payment' => ['entity' => [
                'id' => 'pay_WH_BAD_CUR',
                'order_id' => $orderId,
                'amount' => 19900,
                'currency' => 'USD',
                'status' => 'captured',
                'notes' => ['subscription_payment_id' => $paymentId],
            ]]],
        ])->assertStatus(422)->assertJsonPath('code', 'WEBHOOK_CURRENCY_MISMATCH');

        $this->assertSame(0, BusinessSubscription::where('business_id', 'BIZ-GW')->count());
        $this->assertSame(SubscriptionPayment::STATUS_INITIATED, SubscriptionPayment::findOrFail($paymentId)->status);

        // 4. Valid VERIFIED webhook with matching lowercase currency ('inr') succeeds with 1 entitlement
        $this->postSignedRazorpayWebhook([
            'event' => 'payment.captured',
            'payload' => ['payment' => ['entity' => [
                'id' => 'pay_WH_OK_CUR',
                'order_id' => $orderId,
                'amount' => 19900,
                'currency' => 'inr',
                'status' => 'captured',
                'notes' => ['subscription_payment_id' => $paymentId],
            ]]],
        ])->assertStatus(200)
            ->assertJsonPath('data.processed', true)
            ->assertJsonPath('data.payment_status', SubscriptionPayment::STATUS_VERIFIED);
        $this->assertSame(1, BusinessSubscription::where('business_id', 'BIZ-GW')->count());

        // 5. Ordinary FAILED webhook without amount or currency still succeeds on a separate payment
        $this->freshHttpFake([
            'https://api.razorpay.com/v1/orders' => Http::response(['id' => 'order_RZP_WH_FAIL_NOCUR', 'status' => 'created'], 200),
        ]);
        $init2 = $this->postJson('/api/v1/subscriptions/purchases', [
            'business_id' => 'BIZ-GW',
            'plan_id' => $this->plan->id,
            'idempotency_key' => 'idem-wh-val-fail-2',
        ])->assertStatus(201);
        $paymentId2 = (string) $init2->json('data.payment.id');
        $orderId2 = (string) $init2->json('data.checkout.order_id');

        $this->postSignedRazorpayWebhook([
            'event' => 'payment.failed',
            'payload' => ['payment' => ['entity' => [
                'id' => 'pay_WH_FAIL_NOCUR',
                'order_id' => $orderId2,
                'status' => 'failed',
                'error_reason' => 'network_error',
            ]]],
        ])->assertStatus(200)
            ->assertJsonPath('data.processed', true)
            ->assertJsonPath('data.payment_status', SubscriptionPayment::STATUS_FAILED);
    }

    public function test_razorpay_webhook_notes_fallback_and_conflict_validation(): void
    {
        $razorpay = app(RazorpayGatewayAdapter::class);

        $this->freshHttpFake([
            'https://api.razorpay.com/v1/orders' => Http::response(['id' => 'order_RZP_NOTES_1', 'status' => 'created'], 200),
        ]);
        Sanctum::actingAs($this->owner);
        $init = $this->postJson('/api/v1/subscriptions/purchases', [
            'business_id' => 'BIZ-GW',
            'plan_id' => $this->plan->id,
            'idempotency_key' => 'idem-rzp-notes-1',
        ])->assertStatus(201);
        $paymentId = (string) $init->json('data.payment.id');
        $orderId = (string) $init->json('data.checkout.order_id');

        // 1. Empty payment notes [] + valid order notes -> resolves order-level subscription_payment_id
        $emptyPayNotesEvent = $razorpay->parseWebhookPayload([
            'event' => 'payment.captured',
            'payload' => [
                'payment' => ['entity' => [
                    'id' => 'pay_NOTES_EMPTY',
                    'order_id' => $orderId,
                    'amount' => 19900,
                    'currency' => 'INR',
                    'status' => 'captured',
                    'notes' => [],
                ]],
                'order' => ['entity' => [
                    'id' => $orderId,
                    'notes' => ['subscription_payment_id' => $paymentId],
                ]],
            ],
        ]);
        $this->assertSame($paymentId, $emptyPayNotesEvent->paymentId);

        // If empty payment notes fallback resolves to a DIFFERENT payment ID, orchestrator rejects ownership mismatch
        $this->postSignedRazorpayWebhook([
            'event' => 'payment.captured',
            'payload' => [
                'payment' => ['entity' => [
                    'id' => 'pay_NOTES_EMPTY_BAD',
                    'order_id' => $orderId,
                    'amount' => 19900,
                    'currency' => 'INR',
                    'status' => 'captured',
                    'notes' => [],
                ]],
                'order' => ['entity' => [
                    'id' => $orderId,
                    'notes' => ['subscription_payment_id' => 'WRONG-ORDER-NOTE-ID'],
                ]],
            ],
        ])->assertStatus(403)->assertJsonPath('code', 'WEBHOOK_OWNERSHIP_MISMATCH');

        // 2. Payment notes present without subscription_payment_id + valid order notes -> resolves order-level ID
        $omittedPayIdEvent = $razorpay->parseWebhookPayload([
            'event' => 'payment.captured',
            'payload' => [
                'payment' => ['entity' => [
                    'id' => 'pay_NOTES_OMITTED',
                    'order_id' => $orderId,
                    'amount' => 19900,
                    'currency' => 'INR',
                    'status' => 'captured',
                    'notes' => ['source' => 'checkout'],
                ]],
                'order' => ['entity' => [
                    'id' => $orderId,
                    'notes' => ['subscription_payment_id' => $paymentId],
                ]],
            ],
        ]);
        $this->assertSame($paymentId, $omittedPayIdEvent->paymentId);

        // 3. Conflicting non-empty payment-level and order-level subscription_payment_id -> 403 WEBHOOK_OWNERSHIP_MISMATCH
        $this->postSignedRazorpayWebhook([
            'event' => 'payment.captured',
            'payload' => [
                'payment' => ['entity' => [
                    'id' => 'pay_NOTES_CONFLICT',
                    'order_id' => $orderId,
                    'amount' => 19900,
                    'currency' => 'INR',
                    'status' => 'captured',
                    'notes' => ['subscription_payment_id' => $paymentId],
                ]],
                'order' => ['entity' => [
                    'id' => $orderId,
                    'notes' => ['subscription_payment_id' => 'CONFLICTING-PAYMENT-ID'],
                ]],
            ],
        ])->assertStatus(403)->assertJsonPath('code', 'WEBHOOK_OWNERSHIP_MISMATCH');
        $this->assertSame(0, BusinessSubscription::where('business_id', 'BIZ-GW')->count());

        // 4. Matching subscription_payment_id in both payment notes and order notes -> succeeds cleanly
        $this->postSignedRazorpayWebhook([
            'event' => 'payment.captured',
            'payload' => [
                'payment' => ['entity' => [
                    'id' => 'pay_NOTES_MATCH',
                    'order_id' => $orderId,
                    'amount' => 19900,
                    'currency' => 'INR',
                    'status' => 'captured',
                    'notes' => ['subscription_payment_id' => $paymentId],
                ]],
                'order' => ['entity' => [
                    'id' => $orderId,
                    'notes' => ['subscription_payment_id' => $paymentId],
                ]],
            ],
        ])->assertStatus(200)
            ->assertJsonPath('data.processed', true)
            ->assertJsonPath('data.payment_status', SubscriptionPayment::STATUS_VERIFIED);

        $this->assertSame(1, BusinessSubscription::where('business_id', 'BIZ-GW')->count());
    }

    public function test_paytm_webhook_standard_amount_conversion_and_conflicting_custom_amount_rejection(): void
    {
        $paytm = app(PaytmGatewayAdapter::class);

        // 1. Standard txnAmount / TXNAMOUNT convert from INR major units to paise
        $lowerStd = $paytm->parseWebhookPayload([
            'orderId' => 'PTM_STD_1',
            'txnId' => 'TXN_STD_1',
            'status' => 'TXN_SUCCESS',
            'txnAmount' => '199.00',
            'currency' => 'INR',
        ]);
        $this->assertSame(19900, $lowerStd->amountPaise);

        $upperStd = $paytm->parseWebhookPayload([
            'ORDERID' => 'PTM_STD_2',
            'TXNID' => 'TXN_STD_2',
            'STATUS' => 'TXN_SUCCESS',
            'TXNAMOUNT' => '199.50',
            'CURRENCY' => 'INR',
        ]);
        $this->assertSame(19950, $upperStd->amountPaise);

        // 2. Consistent custom amount_paise + standard txnAmount succeeds cleanly
        $matchingBoth = $paytm->parseWebhookPayload([
            'orderId' => 'PTM_STD_3',
            'txnId' => 'TXN_STD_3',
            'status' => 'TXN_SUCCESS',
            'amount_paise' => 19900,
            'txnAmount' => '199.00',
            'currency' => 'INR',
        ]);
        $this->assertSame(19900, $matchingBoth->amountPaise);

        // 3. Conflicting custom amount_paise vs standard txnAmount is rejected instead of preferring custom field
        try {
            $paytm->parseWebhookPayload([
                'orderId' => 'PTM_CONFLICT_1',
                'txnId' => 'TXN_CONFLICT_1',
                'status' => 'TXN_SUCCESS',
                'amount_paise' => 19900,
                'txnAmount' => '1.00',
                'currency' => 'INR',
            ]);
            $this->fail('Expected conflicting custom amount_paise and standard txnAmount to throw.');
        } catch (SubscriptionException $e) {
            $this->assertSame('WEBHOOK_AMOUNT_MISMATCH', $e->errorCode);
            $this->assertSame(422, $e->statusCode);
        }

        // 4. Conflicting custom amount_paise vs TXNAMOUNT is also rejected
        try {
            $paytm->parseWebhookPayload([
                'ORDERID' => 'PTM_CONFLICT_2',
                'TXNID' => 'TXN_CONFLICT_2',
                'STATUS' => 'TXN_SUCCESS',
                'amount_paise' => 19900,
                'TXNAMOUNT' => '100.00',
                'CURRENCY' => 'INR',
            ]);
            $this->fail('Expected conflicting custom amount_paise and uppercase TXNAMOUNT to throw.');
        } catch (SubscriptionException $e) {
            $this->assertSame('WEBHOOK_AMOUNT_MISMATCH', $e->errorCode);
            $this->assertSame(422, $e->statusCode);
        }
    }

    public function test_apply_status_result_revalidates_order_id_against_locked_attempt_after_lock(): void
    {
        $orchestrator = app(SubscriptionGatewayOrchestrator::class);

        $this->freshHttpFake([
            'https://api.razorpay.com/v1/orders' => Http::response(['id' => 'order_RZP_LOCK_ORIG', 'status' => 'created'], 200),
        ]);
        $init = $orchestrator->initiateCheckout('BIZ-GW', $this->plan->id, 'OWNER-GW', 'idem-lock-order-1');
        $paymentId = (string) $init['payment']->id;
        $attemptId = (string) SubscriptionPaymentAttempt::where('subscription_payment_id', $paymentId)->firstOrFail()->id;

        // Mutate the persisted attempt's external_order_id while fetchTransactionStatus() is in-flight over HTTP
        // so pre-lock check passes ('order_RZP_LOCK_ORIG') while post-lock lockedAttempt has 'order_RZP_LOCK_CHANGED'.
        $this->freshHttpFake([
            'https://api.razorpay.com/v1/orders/order_RZP_LOCK_ORIG/payments' => function () use ($attemptId) {
                SubscriptionPaymentAttempt::where('id', $attemptId)->update([
                    'external_order_id' => 'order_RZP_LOCK_CHANGED',
                ]);

                return Http::response([
                    'entity' => 'collection',
                    'count' => 1,
                    'items' => [[
                        'id' => 'pay_RZP_STALE_ORDER',
                        'order_id' => 'order_RZP_LOCK_ORIG',
                        'amount' => 19900,
                        'currency' => 'INR',
                        'status' => 'captured',
                    ]],
                ], 200);
            },
        ]);

        try {
            $orchestrator->reconcilePayment('BIZ-GW', $paymentId, SubscriptionAuditLog::ACTOR_SUPERUSER, 'ADMIN-GW');
            $this->fail('Expected post-lock external_order_id mismatch rejection.');
        } catch (SubscriptionException $e) {
            $this->assertSame('RECONCILIATION_ORDER_MISMATCH', $e->errorCode);
            $this->assertSame(422, $e->statusCode);
        }

        $this->assertSame(0, BusinessSubscription::where('business_id', 'BIZ-GW')->count());
        $this->assertSame(SubscriptionPayment::STATUS_INITIATED, SubscriptionPayment::findOrFail($paymentId)->status);
    }

    public function test_older_attempt_failure_after_fallback_failed_respects_permanent_supersession(): void
    {
        // Case A: Fallback Attempt #2 fails and transitions parent payment to FAILED; late Attempt #1 failure stays FAILED cleanly
        $ctx1 = $this->initiatePrimaryFallbackPair('idem-perm-sup-1', 'ORDER_PTM_PS1', 'order_RZP_PS2');
        $paymentId1 = $ctx1['payment_id'];

        $this->postSignedRazorpayWebhook([
            'event' => 'payment.failed',
            'payload' => ['payment' => ['entity' => [
                'id' => 'pay_RZP_PS2_FAIL',
                'order_id' => $ctx1['fallback_order_id'],
                'amount' => 19900,
                'currency' => 'INR',
                'status' => 'failed',
                'error_reason' => 'bank_technical_error',
            ]]],
        ])->assertStatus(200)
            ->assertJsonPath('data.processed', true)
            ->assertJsonPath('data.payment_status', SubscriptionPayment::STATUS_FAILED);

        $this->postSignedPaytmWebhook([
            'orderId' => $ctx1['primary_order_id'],
            'txnId' => 'PTM_LATE_FAIL_PS1',
            'subscription_payment_id' => $paymentId1,
            'amount_paise' => 19900,
            'currency' => 'INR',
            'status' => 'TXN_FAILURE',
            'resultMsg' => 'Late failure after fallback already failed',
        ])->assertStatus(200)
            ->assertJsonPath('data.processed', false)
            ->assertJsonPath('data.idempotent_replay', true)
            ->assertJsonPath('data.payment_status', SubscriptionPayment::STATUS_FAILED);

        $this->assertSame(SubscriptionPayment::STATUS_FAILED, SubscriptionPayment::findOrFail($paymentId1)->status);
        $this->assertSame(0, BusinessSubscription::where('business_id', 'BIZ-GW')->count());

        // Case B: Higher-numbered Attempt #2 failed on attempt row while parent payment still INITIATED -> Attempt #1 remains permanently superseded
        $ctx2 = $this->initiatePrimaryFallbackPair('idem-perm-sup-2', 'ORDER_PTM_PS3', 'order_RZP_PS4');
        $paymentId2 = $ctx2['payment_id'];

        SubscriptionPaymentAttempt::where('subscription_payment_id', $paymentId2)
            ->where('attempt_number', 2)
            ->update([
                'attempt_status' => SubscriptionPaymentAttempt::STATUS_TECHNICAL_FAILURE,
                'failure_classification' => SubscriptionPaymentAttempt::FAILURE_GATEWAY_TECHNICAL_ERROR,
            ]);

        $this->postSignedPaytmWebhook([
            'orderId' => $ctx2['primary_order_id'],
            'txnId' => 'PTM_LATE_FAIL_PS3',
            'subscription_payment_id' => $paymentId2,
            'amount_paise' => 19900,
            'currency' => 'INR',
            'status' => 'TXN_FAILURE',
            'resultMsg' => 'Late failure from permanently superseded Attempt #1',
        ])->assertStatus(200)
            ->assertJsonPath('data.processed', false)
            ->assertJsonPath('data.payment_status', SubscriptionPayment::STATUS_INITIATED);

        $this->assertSame(SubscriptionPayment::STATUS_INITIATED, SubscriptionPayment::findOrFail($paymentId2)->status);
        $this->assertNotNull(SubscriptionPaymentEvent::where('payment_id', $paymentId2)
            ->where('external_reference', 'PTM_LATE_FAIL_PS3')
            ->where('reason', 'Ignored failure webhook for superseded attempt while newer attempt remains viable')
            ->first());
    }

    public function test_winning_attempt_failed_webhook_after_verified_is_rejected_without_downgrade_and_preserves_evidence(): void
    {
        $ctx = $this->initiatePrimaryFallbackPair('idem-win-fail-after-ver', 'ORDER_PTM_WF1', 'order_RZP_WF2');
        $paymentId = $ctx['payment_id'];

        // Attempt #2 captures & verifies payment, creating exactly one ACTIVE subscription
        $this->postSignedRazorpayWebhook([
            'event' => 'payment.captured',
            'payload' => ['payment' => ['entity' => [
                'id' => 'pay_RZP_WIN_WF2',
                'order_id' => $ctx['fallback_order_id'],
                'amount' => 19900,
                'currency' => 'INR',
                'status' => 'captured',
                'notes' => ['subscription_payment_id' => $paymentId],
            ]]],
        ])->assertStatus(200)
            ->assertJsonPath('data.processed', true)
            ->assertJsonPath('data.payment_status', SubscriptionPayment::STATUS_VERIFIED);

        $this->assertSame(1, BusinessSubscription::where('business_id', 'BIZ-GW')->count());

        // Now a conflicting FAILED webhook arrives from the SAME winning Attempt #2
        $this->postSignedRazorpayWebhook([
            'event' => 'payment.failed',
            'payload' => ['payment' => ['entity' => [
                'id' => 'pay_RZP_CONF_FAIL_WF2',
                'order_id' => $ctx['fallback_order_id'],
                'amount' => 19900,
                'currency' => 'INR',
                'status' => 'failed',
                'error_reason' => 'late_reversal_or_conflict',
                'notes' => ['subscription_payment_id' => $paymentId],
            ]]],
        ])->assertStatus(409)
            ->assertJsonPath('code', 'WEBHOOK_CONFLICT_ALREADY_VERIFIED')
            ->assertJsonPath('errors.winning_payment_reference', 'pay_RZP_WIN_WF2')
            ->assertJsonPath('errors.conflicting_transaction_id', 'pay_RZP_CONF_FAIL_WF2');

        // Verified entitlement, payment status, winning reference, and winning attempt remain untouched
        $freshPayment = SubscriptionPayment::findOrFail($paymentId);
        $this->assertSame(SubscriptionPayment::STATUS_VERIFIED, $freshPayment->status);
        $this->assertSame('pay_RZP_WIN_WF2', $freshPayment->payment_reference);
        $this->assertSame(1, BusinessSubscription::where('business_id', 'BIZ-GW')->count());
        $this->assertSame(BusinessSubscription::STATUS_ACTIVE, $freshPayment->subscription->status);

        $winningAttempt = SubscriptionPaymentAttempt::where('subscription_payment_id', $paymentId)
            ->where('attempt_number', 2)
            ->firstOrFail();
        $this->assertSame(SubscriptionPaymentAttempt::STATUS_VERIFIED, $winningAttempt->attempt_status);
        $this->assertSame('pay_RZP_WIN_WF2', $winningAttempt->external_transaction_id);

        // Evidence and audit trail were committed rather than rolled back
        $this->assertCount(1, $winningAttempt->gateway_response_payload['conflicting_failure_notifications'] ?? []);
        $this->assertSame(
            'pay_RZP_CONF_FAIL_WF2',
            $winningAttempt->gateway_response_payload['conflicting_failure_notifications'][0]['external_transaction_id'] ?? null
        );
        $this->assertNotNull(SubscriptionPaymentEvent::where('payment_id', $paymentId)
            ->where('external_reference', 'pay_RZP_CONF_FAIL_WF2')
            ->where('to_status', SubscriptionPayment::STATUS_VERIFIED)
            ->first());
        $this->assertSame(1, SubscriptionAuditLog::where('payment_id', $paymentId)
            ->where('event_type', 'PAYMENT_CONFLICTING_WEBHOOK_AFTER_VERIFICATION')
            ->count());
    }

    public function test_unconfigured_razorpay_is_not_ready_cannot_be_enabled_and_fails_unavailable(): void
    {
        $razorpay = app(RazorpayGatewayAdapter::class);
        $this->assertTrue($razorpay->isConfigured());
        $this->assertTrue($razorpay->isIntegrationReady());
        $this->assertNull($razorpay->readinessReason());

        foreach (['key_id', 'key_secret', 'webhook_secret'] as $missingKey) {
            config([
                'subscription.gateways.razorpay.key_id' => $missingKey === 'key_id' ? '' : 'rzp_key_1',
                'subscription.gateways.razorpay.key_secret' => $missingKey === 'key_secret' ? '' : 'rzp_sec_1',
                'subscription.gateways.razorpay.webhook_secret' => $missingKey === 'webhook_secret' ? '' : 'RZP_WH_SEC',
            ]);

            $this->assertFalse($razorpay->isConfigured(), "Expected Razorpay unconfigured when {$missingKey} is missing.");
            $this->assertFalse($razorpay->isIntegrationReady(), "Expected Razorpay not ready when {$missingKey} is missing.");
            $this->assertNotEmpty((string) $razorpay->readinessReason());

            Sanctum::actingAs($this->admin);
            $gatewaysRes = $this->getJson('/api/v1/superuser/payment-gateways')->assertStatus(200);
            $rzpCfg = collect($gatewaysRes->json('data.gateways'))->firstWhere('provider', PaymentGatewayConfig::PROVIDER_RAZORPAY);
            $this->assertFalse($rzpCfg['credentials_configured']);
            $this->assertFalse($rzpCfg['is_integration_ready']);
            $this->assertFalse($rzpCfg['is_enabled']);
            $this->assertFalse($gatewaysRes->json('data.online_payment_available'));

            $this->putJson('/api/v1/superuser/payment-gateways/RAZORPAY', [
                'is_enabled' => true,
                'reason' => "Try enabling with missing {$missingKey}",
            ])->assertStatus(422)->assertJsonPath('code', 'GATEWAY_INTEGRATION_NOT_READY');

            Sanctum::actingAs($this->owner);
            $this->getJson('/api/v1/subscriptions/plans')
                ->assertStatus(200)
                ->assertJsonPath('data.online_payment_available', false);
            $this->getJson('/api/v1/subscriptions/current?business_id=BIZ-GW')
                ->assertStatus(200)
                ->assertJsonPath('data.online_payment_available', false);
            $this->postJson('/api/v1/subscriptions/purchases', [
                'business_id' => 'BIZ-GW',
                'plan_id' => $this->plan->id,
                'idempotency_key' => "idem-rzp-missing-{$missingKey}",
            ])->assertStatus(503)->assertJsonPath('code', 'PAYMENT_GATEWAYS_UNAVAILABLE');
        }
    }

    public function test_priority_order_preserved_and_fallback_does_not_ping_pong_to_already_failed_primary(): void
    {
        PaymentGatewayConfig::updateOrCreate(
            ['provider' => PaymentGatewayConfig::PROVIDER_PAYTM],
            ['display_name' => 'Paytm', 'is_enabled' => true, 'priority' => 1, 'mode' => 'SANDBOX']
        );
        PaymentGatewayConfig::updateOrCreate(
            ['provider' => PaymentGatewayConfig::PROVIDER_RAZORPAY],
            ['display_name' => 'Razorpay', 'is_enabled' => true, 'priority' => 2, 'mode' => 'SANDBOX']
        );

        $primaryCalls = 0;
        $this->bindTestPrimaryAdapter(
            createOrderFn: function () use (&$primaryCalls): GatewayOrderResult {
                $primaryCalls++;

                return new GatewayOrderResult(
                    succeeded: false,
                    externalOrderId: "ORDER_PTM_NO_LOOP_{$primaryCalls}",
                    failureClassification: SubscriptionPaymentAttempt::FAILURE_GATEWAY_OUTAGE,
                    errorCode: 'PTM_OUTAGE',
                    errorMessage: 'Paytm temporarily unavailable',
                );
            }
        );

        // Confirm Paytm priority 1 and Razorpay priority 2
        Sanctum::actingAs($this->admin);
        $list = $this->getJson('/api/v1/superuser/payment-gateways')->assertStatus(200);
        $gateways = collect($list->json('data.gateways'));
        $this->assertSame(1, $gateways->firstWhere('provider', PaymentGatewayConfig::PROVIDER_PAYTM)['priority']);
        $this->assertTrue($gateways->firstWhere('provider', PaymentGatewayConfig::PROVIDER_PAYTM)['is_primary']);
        $this->assertSame(2, $gateways->firstWhere('provider', PaymentGatewayConfig::PROVIDER_RAZORPAY)['priority']);
        $this->assertFalse($gateways->firstWhere('provider', PaymentGatewayConfig::PROVIDER_RAZORPAY)['is_primary']);

        // Attempt #1 (PAYTM) outage -> fallback Attempt #2 (RAZORPAY) times out (HTTP ConnectionException)
        $this->freshHttpFake([
            'https://api.razorpay.com/v1/orders' => function () {
                throw new ConnectionException('Razorpay connect timeout');
            },
        ]);

        Sanctum::actingAs($this->owner);
        $this->postJson('/api/v1/subscriptions/purchases', [
            'business_id' => 'BIZ-GW',
            'plan_id' => $this->plan->id,
            'idempotency_key' => 'idem-no-pingpong-1',
        ])->assertStatus(409)->assertJsonPath('code', 'GATEWAY_RECONCILIATION_PENDING');

        $this->assertSame(1, $primaryCalls);

        // Retry after Razorpay order-payments reconciliation confirms Razorpay failed: must NOT re-select failed PAYTM
        $payment = SubscriptionPayment::where('idempotency_key', 'idem-no-pingpong-1')->firstOrFail();
        $attempt2 = SubscriptionPaymentAttempt::where('subscription_payment_id', $payment->id)
            ->where('attempt_number', 2)
            ->firstOrFail();
        $attempt2->external_order_id = 'order_RZP_TMO_RECON';
        $attempt2->save();

        $this->freshHttpFake([
            'https://api.razorpay.com/v1/orders/order_RZP_TMO_RECON/payments' => Http::response([
                'items' => [[
                    'id' => 'pay_RZP_TECH_FAIL_2',
                    'order_id' => 'order_RZP_TMO_RECON',
                    'status' => 'failed',
                    'error_source' => 'bank',
                    'error_code' => 'GATEWAY_ERROR',
                    'error_reason' => 'issuer_timeout',
                ]],
            ], 200),
        ]);

        $this->postJson('/api/v1/subscriptions/purchases', [
            'business_id' => 'BIZ-GW',
            'plan_id' => $this->plan->id,
            'idempotency_key' => 'idem-no-pingpong-1',
        ])->assertStatus(502)->assertJsonPath('code', 'GATEWAY_RECONCILED_FAILED');

        $this->assertSame(1, $primaryCalls, 'Primary gateway must not be re-selected after fallback failure.');
        $this->assertSame(2, SubscriptionPaymentAttempt::where('subscription_payment_id', $payment->id)->count());
        $this->assertSame(SubscriptionPayment::STATUS_FAILED, $payment->fresh()->status);
        $this->assertSame(0, BusinessSubscription::where('business_id', 'BIZ-GW')->count());

        // Disabling Razorpay falls back cleanly to PAYTM-only when PAYTM is ready; disabling both -> 503
        Sanctum::actingAs($this->admin);
        $this->putJson('/api/v1/superuser/payment-gateways/RAZORPAY', ['is_enabled' => false])->assertStatus(200);
        Sanctum::actingAs($this->owner);
        $this->postJson('/api/v1/subscriptions/purchases', [
            'business_id' => 'BIZ-GW',
            'plan_id' => $this->plan->id,
            'idempotency_key' => 'idem-rzp-disabled-no-fb',
        ])->assertStatus(502)->assertJsonPath('errors.fallback_attempted', false);

        Sanctum::actingAs($this->admin);
        $this->putJson('/api/v1/superuser/payment-gateways/PAYTM', ['is_enabled' => false])->assertStatus(200);
        Sanctum::actingAs($this->owner);
        $this->postJson('/api/v1/subscriptions/purchases', [
            'business_id' => 'BIZ-GW',
            'plan_id' => $this->plan->id,
            'idempotency_key' => 'idem-both-disabled-check',
        ])->assertStatus(503)->assertJsonPath('code', 'PAYMENT_GATEWAYS_UNAVAILABLE');
    }

    public function test_concurrent_checkout_with_same_idempotency_key_rejects_in_flight_duplicate_and_replays_once_created(): void
    {
        PaymentGatewayConfig::updateOrCreate(
            ['provider' => PaymentGatewayConfig::PROVIDER_PAYTM],
            ['display_name' => 'Paytm', 'is_enabled' => true, 'priority' => 1, 'mode' => 'SANDBOX']
        );

        $createOrderCalls = 0;
        $overlappingResult = null;
        $idempotencyKey = 'idem-concurrent-same-key';

        $this->bindTestPrimaryAdapter(
            createOrderFn: function () use (&$createOrderCalls, &$overlappingResult, $idempotencyKey): GatewayOrderResult {
                $createOrderCalls++;

                if ($createOrderCalls === 1) {
                    try {
                        app(SubscriptionGatewayOrchestrator::class)->initiateCheckout(
                            businessId: 'BIZ-GW',
                            planId: (string) $this->plan->id,
                            actorId: (string) $this->owner->id,
                            idempotencyKey: $idempotencyKey,
                        );
                        $overlappingResult = 'unexpected_success';
                    } catch (SubscriptionException $e) {
                        $overlappingResult = [
                            'code' => $e->errorCode,
                            'status' => $e->statusCode,
                        ];
                    }
                }

                return new GatewayOrderResult(
                    succeeded: true,
                    externalOrderId: 'ptm_ord_single_1',
                    checkoutPayload: [
                        'gateway' => PaymentGatewayConfig::PROVIDER_PAYTM,
                        'order_id' => 'ptm_ord_single_1',
                        'txn_token' => 'tok_single_1',
                    ],
                );
            }
        );

        Sanctum::actingAs($this->owner);
        $firstResponse = $this->postJson('/api/v1/subscriptions/purchases', [
            'business_id' => 'BIZ-GW',
            'plan_id' => $this->plan->id,
            'idempotency_key' => $idempotencyKey,
        ])->assertStatus(201);

        $firstResponse
            ->assertJsonPath('data.idempotent_replay', false)
            ->assertJsonPath('data.checkout.order_id', 'ptm_ord_single_1');

        $this->assertSame(['code' => 'CHECKOUT_IN_PROGRESS', 'status' => 409], $overlappingResult);
        $this->assertSame(1, $createOrderCalls);

        $payments = SubscriptionPayment::query()
            ->where('business_id', 'BIZ-GW')
            ->where('idempotency_key', $idempotencyKey)
            ->get();
        $this->assertCount(1, $payments);
        $this->assertCount(1, SubscriptionPaymentAttempt::query()->where('subscription_payment_id', $payments->first()->id)->get());

        $replayResponse = $this->postJson('/api/v1/subscriptions/purchases', [
            'business_id' => 'BIZ-GW',
            'plan_id' => $this->plan->id,
            'idempotency_key' => $idempotencyKey,
        ])->assertStatus(200);

        $replayResponse
            ->assertJsonPath('data.idempotent_replay', true)
            ->assertJsonPath('data.payment.id', (string) $payments->first()->id)
            ->assertJsonPath('data.checkout.order_id', 'ptm_ord_single_1');

        $this->assertSame(1, $createOrderCalls);
    }

    public function test_concurrent_fallback_creation_rejects_in_flight_duplicate_and_replays_once_created(): void
    {
        PaymentGatewayConfig::updateOrCreate(
            ['provider' => PaymentGatewayConfig::PROVIDER_PAYTM],
            ['display_name' => 'Paytm', 'is_enabled' => true, 'priority' => 1, 'mode' => 'SANDBOX']
        );

        $idempotencyKey = 'idem-concurrent-fallback-key';
        $primaryCalls = 0;
        $razorpayCalls = 0;
        $overlappingResult = null;

        $this->bindTestPrimaryAdapter(
            createOrderFn: function () use (&$primaryCalls): GatewayOrderResult {
                $primaryCalls++;

                return new GatewayOrderResult(
                    succeeded: false,
                    externalOrderId: 'ptm_ord_fail_1',
                    failureClassification: SubscriptionPaymentAttempt::FAILURE_GATEWAY_OUTAGE,
                    errorCode: 'PTM_503',
                    errorMessage: 'Paytm unavailable',
                );
            }
        );

        $this->freshHttpFake([
            'https://api.razorpay.com/v1/orders' => function () use (&$razorpayCalls, &$overlappingResult, $idempotencyKey) {
                $razorpayCalls++;

                if ($razorpayCalls === 1) {
                    try {
                        app(SubscriptionGatewayOrchestrator::class)->initiateCheckout(
                            businessId: 'BIZ-GW',
                            planId: (string) $this->plan->id,
                            actorId: (string) $this->owner->id,
                            idempotencyKey: $idempotencyKey,
                        );
                        $overlappingResult = 'unexpected_success';
                    } catch (SubscriptionException $e) {
                        $overlappingResult = [
                            'code' => $e->errorCode,
                            'status' => $e->statusCode,
                        ];
                    }
                }

                return Http::response(['id' => 'order_rzp_single_fb', 'status' => 'created'], 200);
            },
        ]);

        Sanctum::actingAs($this->owner);
        $firstResponse = $this->postJson('/api/v1/subscriptions/purchases', [
            'business_id' => 'BIZ-GW',
            'plan_id' => $this->plan->id,
            'idempotency_key' => $idempotencyKey,
        ])->assertStatus(201);

        $firstResponse
            ->assertJsonPath('data.fallback_used', true)
            ->assertJsonPath('data.checkout.order_id', 'order_rzp_single_fb');

        $this->assertSame(['code' => 'CHECKOUT_IN_PROGRESS', 'status' => 409], $overlappingResult);
        $this->assertSame(1, $primaryCalls);
        $this->assertSame(1, $razorpayCalls);

        $payment = SubscriptionPayment::query()
            ->where('business_id', 'BIZ-GW')
            ->where('idempotency_key', $idempotencyKey)
            ->firstOrFail();

        $attempts = SubscriptionPaymentAttempt::query()
            ->where('subscription_payment_id', $payment->id)
            ->orderBy('attempt_number')
            ->get();
        $this->assertCount(2, $attempts);
        $this->assertSame(PaymentGatewayConfig::PROVIDER_PAYTM, $attempts[0]->gateway_provider);
        $this->assertSame(PaymentGatewayConfig::PROVIDER_RAZORPAY, $attempts[1]->gateway_provider);

        $replayResponse = $this->postJson('/api/v1/subscriptions/purchases', [
            'business_id' => 'BIZ-GW',
            'plan_id' => $this->plan->id,
            'idempotency_key' => $idempotencyKey,
        ])->assertStatus(200);

        $replayResponse
            ->assertJsonPath('data.idempotent_replay', true)
            ->assertJsonPath('data.fallback_used', true)
            ->assertJsonPath('data.payment.id', (string) $payment->id)
            ->assertJsonPath('data.checkout.order_id', 'order_rzp_single_fb');

        $this->assertSame(1, $primaryCalls);
        $this->assertSame(1, $razorpayCalls);
    }

    /**
     * Initiate a real single-attempt Razorpay checkout for webhook idempotency tests.
     *
     * @return array{payment_id: string, order_id: string}
     */
    private function initiateRazorpayCheckout(
        string $idempotencyKey,
        string $orderId,
        string $businessId = 'BIZ-GW'
    ): array {
        PaymentGatewayConfig::query()
            ->where('provider', PaymentGatewayConfig::PROVIDER_PAYTM)
            ->update(['is_enabled' => false]);

        $this->freshHttpFake([
            'https://api.razorpay.com/v1/orders' => Http::response(['id' => $orderId, 'status' => 'created'], 200),
        ]);

        Sanctum::actingAs($this->owner);
        $res = $this->postJson('/api/v1/subscriptions/purchases', [
            'business_id' => $businessId,
            'plan_id' => $this->plan->id,
            'idempotency_key' => $idempotencyKey,
        ])->assertStatus(201);

        PaymentGatewayConfig::query()
            ->where('provider', PaymentGatewayConfig::PROVIDER_PAYTM)
            ->update(['is_enabled' => true]);

        return [
            'payment_id' => (string) $res->json('data.payment.id'),
            'order_id' => $orderId,
        ];
    }

    /**
     * Initiate a real single-attempt Paytm checkout using real PaytmGatewayAdapter webhook verification & parsing.
     *
     * @return array{payment_id: string, order_id: string}
     */
    private function initiatePaytmCheckout(
        string $idempotencyKey,
        string $orderId,
        string $businessId = 'BIZ-GW'
    ): array {
        config([
            'subscription.gateways.paytm.website' => 'WEBSTAGING',
            'subscription.gateways.paytm.callback_url' => 'https://example.test/api/v1/webhooks/payments/paytm',
            'subscription.gateways.paytm.sandbox_verified' => true,
        ]);

        app()->instance('subscription.gateway.PAYTM', new class($orderId) extends PaytmGatewayAdapter
        {
            public function __construct(private string $orderId) {}

            public function isIntegrationReady(): bool
            {
                return true;
            }

            public function createOrder(
                SubscriptionPayment $payment,
                string $gatewayIdempotencyKey,
                array $context = []
            ): GatewayOrderResult {
                return new GatewayOrderResult(
                    succeeded: true,
                    externalOrderId: $this->orderId,
                    checkoutPayload: [
                        'gateway' => PaymentGatewayConfig::PROVIDER_PAYTM,
                        'order_id' => $this->orderId,
                        'txn_token' => 'ptm_tok_'.$this->orderId,
                        'amount_paise' => (int) $payment->amount_paise,
                        'currency' => (string) $payment->currency,
                    ],
                    rawResponse: ['orderId' => $this->orderId, 'status' => 'created'],
                );
            }
        });

        PaymentGatewayConfig::updateOrCreate(
            ['provider' => PaymentGatewayConfig::PROVIDER_PAYTM],
            ['display_name' => 'Paytm', 'is_enabled' => true, 'priority' => 1, 'mode' => 'SANDBOX']
        );

        Sanctum::actingAs($this->owner);
        $res = $this->postJson('/api/v1/subscriptions/purchases', [
            'business_id' => $businessId,
            'plan_id' => $this->plan->id,
            'idempotency_key' => $idempotencyKey,
        ])->assertStatus(201);

        return [
            'payment_id' => (string) $res->json('data.payment.id'),
            'order_id' => (string) $res->json('data.checkout.order_id'),
        ];
    }

    private function buildRazorpayCapturedPayload(
        string $paymentId,
        string $orderId,
        string $rzpPayId = 'pay_rzp_idem_1',
        int $amount = 19900
    ): array {
        return [
            'event' => 'payment.captured',
            'payload' => [
                'payment' => [
                    'entity' => [
                        'id' => $rzpPayId,
                        'order_id' => $orderId,
                        'status' => 'captured',
                        'amount' => $amount,
                        'currency' => 'INR',
                        'notes' => ['subscription_payment_id' => $paymentId],
                    ],
                ],
            ],
        ];
    }

    public function test_webhook_events_migration_rollback_and_rerun(): void
    {
        $migration = require database_path('migrations/2026_12_16_000012_create_gateway_webhook_events_table.php');
        $migration->down();
        $this->assertFalse(Schema::hasTable('gateway_webhook_events'));

        $migration->up();
        $this->assertTrue(Schema::hasTable('gateway_webhook_events'));
    }

    public function test_same_gateway_event_id_and_payload_delivered_twice_and_replayed_after_activation_is_idempotent(): void
    {
        $ctx = $this->initiateRazorpayCheckout('idem-wh-dup-1', 'order_rzp_idem_1');
        $payload = $this->buildRazorpayCapturedPayload($ctx['payment_id'], $ctx['order_id'], 'pay_rzp_idem_1');
        $headers = ['HTTP_X_RAZORPAY_EVENT_ID' => 'evt_rzp_dup_001'];

        $first = $this->postSignedRazorpayWebhook($payload, $headers)
            ->assertStatus(200)
            ->assertJsonPath('data.processed', true)
            ->assertJsonPath('data.idempotent_replay', false)
            ->assertJsonPath('data.payment_status', SubscriptionPayment::STATUS_VERIFIED);

        $subId = (string) $first->json('data.subscription_id');
        $this->assertNotEmpty($subId);
        $this->assertSame(1, BusinessSubscription::where('business_id', 'BIZ-GW')->count());

        // Delivery 2: identical event ID & identical payload
        $this->postSignedRazorpayWebhook($payload, $headers)
            ->assertStatus(200)
            ->assertJsonPath('data.processed', false)
            ->assertJsonPath('data.idempotent_replay', true)
            ->assertJsonPath('data.payment_status', SubscriptionPayment::STATUS_VERIFIED)
            ->assertJsonPath('data.subscription_id', $subId);

        // Delivery 3: replayed again while subscription is ACTIVE with reordered JSON keys
        $reorderedPayload = [
            'payload' => $payload['payload'],
            'event' => $payload['event'],
        ];
        $this->postSignedRazorpayWebhook($reorderedPayload, $headers)
            ->assertStatus(200)
            ->assertJsonPath('data.processed', false)
            ->assertJsonPath('data.idempotent_replay', true)
            ->assertJsonPath('data.subscription_id', $subId);

        $this->assertSame(1, BusinessSubscription::where('business_id', 'BIZ-GW')->count());
        $inbox = GatewayWebhookEventRecord::query()
            ->where('gateway_provider', PaymentGatewayConfig::PROVIDER_RAZORPAY)
            ->where('gateway_event_id', 'evt_rzp_dup_001')
            ->firstOrFail();

        $this->assertSame(GatewayWebhookEventRecord::STATUS_COMPLETED, $inbox->processing_status);
        $this->assertSame(GatewayWebhookEventRecord::SOURCE_PROVIDER_HEADER, $inbox->event_id_source);
        $this->assertSame(3, $inbox->delivery_count);
    }

    public function test_same_event_id_replayed_after_refund_and_cancellation_returns_200_without_late_capture(): void
    {
        // Case A: Refunded payment replay
        $ctxRefund = $this->initiateRazorpayCheckout('idem-wh-ref-1', 'order_rzp_ref_1');
        $refundPayload = $this->buildRazorpayCapturedPayload($ctxRefund['payment_id'], $ctxRefund['order_id'], 'pay_rzp_ref_1');
        $refundHeaders = ['HTTP_X_RAZORPAY_EVENT_ID' => 'evt_rzp_ref_001'];

        $this->postSignedRazorpayWebhook($refundPayload, $refundHeaders)
            ->assertStatus(200)
            ->assertJsonPath('data.payment_status', SubscriptionPayment::STATUS_VERIFIED);

        $refundPayment = SubscriptionPayment::findOrFail($ctxRefund['payment_id']);
        $refundPayment->status = SubscriptionPayment::STATUS_REFUNDED;
        $refundPayment->refund_reference = 'rfnd_test_1';
        $refundPayment->save();

        $this->postSignedRazorpayWebhook($refundPayload, $refundHeaders)
            ->assertStatus(200)
            ->assertJsonPath('data.processed', false)
            ->assertJsonPath('data.idempotent_replay', true)
            ->assertJsonPath('data.payment_status', SubscriptionPayment::STATUS_REFUNDED);

        $refundAttempt = SubscriptionPaymentAttempt::where('subscription_payment_id', $ctxRefund['payment_id'])->firstOrFail();
        $this->assertEmpty($refundAttempt->gateway_response_payload['late_captures'] ?? []);

        // Case B: Cancelled payment replay (e.g. a previously processed event replayed after cancellation)
        $ctxCancel = $this->initiateRazorpayCheckout('idem-wh-can-1', 'order_rzp_can_1');
        $cancelPayload = $this->buildRazorpayCapturedPayload($ctxCancel['payment_id'], $ctxCancel['order_id'], 'pay_rzp_can_1');
        $cancelHeaders = ['HTTP_X_RAZORPAY_EVENT_ID' => 'evt_rzp_can_001'];

        $this->postSignedRazorpayWebhook($cancelPayload, $cancelHeaders)->assertStatus(200);

        $cancelPayment = SubscriptionPayment::findOrFail($ctxCancel['payment_id']);
        $cancelPayment->status = SubscriptionPayment::STATUS_CANCELLED;
        $cancelPayment->save();

        $this->postSignedRazorpayWebhook($cancelPayload, $cancelHeaders)
            ->assertStatus(200)
            ->assertJsonPath('data.processed', false)
            ->assertJsonPath('data.idempotent_replay', true)
            ->assertJsonPath('data.payment_status', SubscriptionPayment::STATUS_CANCELLED);

        $cancelAttempt = SubscriptionPaymentAttempt::where('subscription_payment_id', $ctxCancel['payment_id'])->firstOrFail();
        $this->assertEmpty($cancelAttempt->gateway_response_payload['late_captures'] ?? []);
    }

    public function test_same_event_id_with_different_payload_returns_409_and_preserves_conflict_evidence(): void
    {
        $ctx = $this->initiateRazorpayCheckout('idem-wh-conflict-1', 'order_rzp_conf_1');
        $payload = $this->buildRazorpayCapturedPayload($ctx['payment_id'], $ctx['order_id'], 'pay_rzp_conf_1', 19900);
        $headers = ['HTTP_X_RAZORPAY_EVENT_ID' => 'evt_rzp_conf_001'];

        $this->postSignedRazorpayWebhook($payload, $headers)
            ->assertStatus(200)
            ->assertJsonPath('data.payment_status', SubscriptionPayment::STATUS_VERIFIED);

        $tamperedPayload = $this->buildRazorpayCapturedPayload($ctx['payment_id'], $ctx['order_id'], 'pay_rzp_conf_tampered', 29900);

        $this->postSignedRazorpayWebhook($tamperedPayload, $headers)
            ->assertStatus(409)
            ->assertJsonPath('code', 'WEBHOOK_EVENT_PAYLOAD_CONFLICT');

        $inbox = GatewayWebhookEventRecord::query()
            ->where('gateway_provider', PaymentGatewayConfig::PROVIDER_RAZORPAY)
            ->where('gateway_event_id', 'evt_rzp_conf_001')
            ->firstOrFail();

        $this->assertSame(GatewayWebhookEventRecord::STATUS_COMPLETED, $inbox->processing_status);
        $this->assertSame(2, $inbox->delivery_count);
        $this->assertCount(1, $inbox->conflict_payload ?? []);
        $this->assertNotEmpty($inbox->conflict_payload[0]['incoming_payload_sha256'] ?? null);

        $audit = SubscriptionAuditLog::query()
            ->where('event_type', 'WEBHOOK_EVENT_PAYLOAD_CONFLICT')
            ->where('business_id', 'BIZ-GW')
            ->first();
        $this->assertNotNull($audit);
    }

    public function test_different_event_ids_with_same_payment_reference_follow_payment_level_checks(): void
    {
        $ctxA = $this->initiateRazorpayCheckout('idem-wh-refreuse-a', 'order_rzp_reuse_a');
        $payloadA = $this->buildRazorpayCapturedPayload($ctxA['payment_id'], $ctxA['order_id'], 'pay_shared_ref_1');

        $this->postSignedRazorpayWebhook($payloadA, ['HTTP_X_RAZORPAY_EVENT_ID' => 'evt_rzp_ref_a1'])
            ->assertStatus(200)
            ->assertJsonPath('data.payment_status', SubscriptionPayment::STATUS_VERIFIED);

        // Distinct event ID with exact same payment & payment reference hits payment-level idempotency
        $this->postSignedRazorpayWebhook($payloadA, ['HTTP_X_RAZORPAY_EVENT_ID' => 'evt_rzp_ref_a2'])
            ->assertStatus(200)
            ->assertJsonPath('data.idempotent_replay', true)
            ->assertJsonPath('data.payment_status', SubscriptionPayment::STATUS_VERIFIED);

        $this->assertSame(
            2,
            GatewayWebhookEventRecord::where('gateway_provider', PaymentGatewayConfig::PROVIDER_RAZORPAY)->count()
        );
        $this->assertSame(1, BusinessSubscription::where('business_id', 'BIZ-GW')->count());

        // Brand new event ID reusing the same gateway payment_reference on another business's checkout is blocked by verified_reference_slot
        Business::create(['id' => 'BIZ-GW-2', 'name' => 'Second Gateway Biz', 'owner_uid' => $this->owner->id]);
        $ctxB = $this->initiateRazorpayCheckout('idem-wh-refreuse-b', 'order_rzp_reuse_b', 'BIZ-GW-2');
        $payloadB = $this->buildRazorpayCapturedPayload($ctxB['payment_id'], $ctxB['order_id'], 'pay_shared_ref_1');

        $this->postSignedRazorpayWebhook($payloadB, ['HTTP_X_RAZORPAY_EVENT_ID' => 'evt_rzp_ref_b1'])
            ->assertStatus(409)
            ->assertJsonPath('code', 'DUPLICATE_PAYMENT_REFERENCE');

        $this->assertSame(0, BusinessSubscription::where('business_id', 'BIZ-GW-2')->count());
    }

    public function test_new_event_id_reporting_late_capture_after_cancellation_or_refund_records_evidence_and_grants_no_entitlement(): void
    {
        // Cancelled payment receiving a brand-new capture event
        $ctxCancel = $this->initiateRazorpayCheckout('idem-wh-late-can', 'order_rzp_late_can');
        $paymentCancel = SubscriptionPayment::findOrFail($ctxCancel['payment_id']);
        $paymentCancel->status = SubscriptionPayment::STATUS_CANCELLED;
        $paymentCancel->save();

        $latePayload = $this->buildRazorpayCapturedPayload($ctxCancel['payment_id'], $ctxCancel['order_id'], 'pay_late_can_1');
        $lateHeaders = ['HTTP_X_RAZORPAY_EVENT_ID' => 'evt_rzp_late_can_1'];

        $this->postSignedRazorpayWebhook($latePayload, $lateHeaders)
            ->assertStatus(409)
            ->assertJsonPath('code', 'INVALID_PAYMENT_STATE_FOR_WEBHOOK');

        $paymentCancel->refresh();
        $this->assertSame(SubscriptionPayment::STATUS_CANCELLED, $paymentCancel->status);
        $this->assertNull($paymentCancel->business_subscription_id);
        $attemptCancel = SubscriptionPaymentAttempt::where('subscription_payment_id', $ctxCancel['payment_id'])->firstOrFail();
        $this->assertCount(1, $attemptCancel->gateway_response_payload['late_captures'] ?? []);
        $this->assertSame(0, BusinessSubscription::where('business_id', 'BIZ-GW')->count());

        // Replaying THAT same late-capture event ID is an idempotent 200 and does NOT append a 2nd late capture
        $this->postSignedRazorpayWebhook($latePayload, $lateHeaders)
            ->assertStatus(200)
            ->assertJsonPath('data.idempotent_replay', true);

        $attemptCancel->refresh();
        $this->assertCount(1, $attemptCancel->gateway_response_payload['late_captures'] ?? []);

        // Refunded payment receiving a brand-new capture event
        $ctxRefund = $this->initiateRazorpayCheckout('idem-wh-late-ref', 'order_rzp_late_ref');
        $paymentRefund = SubscriptionPayment::findOrFail($ctxRefund['payment_id']);
        $paymentRefund->status = SubscriptionPayment::STATUS_REFUNDED;
        $paymentRefund->refund_reference = 'rfnd_late_1';
        $paymentRefund->save();

        $lateRefundPayload = $this->buildRazorpayCapturedPayload($ctxRefund['payment_id'], $ctxRefund['order_id'], 'pay_late_ref_1');
        $this->postSignedRazorpayWebhook($lateRefundPayload, ['HTTP_X_RAZORPAY_EVENT_ID' => 'evt_rzp_late_ref_1'])
            ->assertStatus(409)
            ->assertJsonPath('code', 'INVALID_PAYMENT_STATE_FOR_WEBHOOK');

        $attemptRefund = SubscriptionPaymentAttempt::where('subscription_payment_id', $ctxRefund['payment_id'])->firstOrFail();
        $this->assertCount(1, $attemptRefund->gateway_response_payload['late_captures'] ?? []);
        $this->assertSame(0, BusinessSubscription::where('business_id', 'BIZ-GW')->count());
    }

    public function test_different_event_ids_cannot_bypass_ownership_or_amount_validation(): void
    {
        $ctx = $this->initiateRazorpayCheckout('idem-wh-val-1', 'order_rzp_val_1');
        $otherPaymentId = '00000000-0000-0000-0000-000000000999';

        // Mismatched payment ownership
        $wrongOwnerPayload = $this->buildRazorpayCapturedPayload($otherPaymentId, $ctx['order_id'], 'pay_val_own_1', 19900);
        $this->postSignedRazorpayWebhook($wrongOwnerPayload, ['HTTP_X_RAZORPAY_EVENT_ID' => 'evt_rzp_val_own_1'])
            ->assertStatus(403);

        // Mismatched amount
        $wrongAmountPayload = $this->buildRazorpayCapturedPayload($ctx['payment_id'], $ctx['order_id'], 'pay_val_amt_1', 100);
        $this->postSignedRazorpayWebhook($wrongAmountPayload, ['HTTP_X_RAZORPAY_EVENT_ID' => 'evt_rzp_val_amt_1'])
            ->assertStatus(422);

        $payment = SubscriptionPayment::findOrFail($ctx['payment_id']);
        $this->assertSame(SubscriptionPayment::STATUS_INITIATED, $payment->status);
        $this->assertSame(0, BusinessSubscription::where('business_id', 'BIZ-GW')->count());
    }

    public function test_duplicate_pending_and_failed_webhooks_do_not_append_duplicate_payment_events(): void
    {
        // Pending via headerless Paytm payload fallback (reordered keys -> identical canonical sha256)
        $ptmCtx = $this->initiatePaytmCheckout('idem-wh-ptm-pend', 'ORDER_PTM_PEND_1');
        $pendBaseParams = [
            'MID' => 'PTM_MID_1',
            'ORDERID' => $ptmCtx['order_id'],
            'TXNID' => 'PTM_TXN_PEND_1',
            'STATUS' => 'PENDING',
            'RESPCODE' => '400',
            'RESPMSG' => 'Pending',
            'MERC_UNQ_REF' => $ptmCtx['payment_id'],
        ];
        $pendChecksum = PaytmChecksum::generateSignature($pendBaseParams, 'PTM_KEY_1');
        $pendPayload1 = array_merge($pendBaseParams, ['CHECKSUMHASH' => $pendChecksum]);
        $pendPayload2 = [
            'CHECKSUMHASH' => $pendChecksum,
            'MERC_UNQ_REF' => $ptmCtx['payment_id'],
            'RESPMSG' => 'Pending',
            'RESPCODE' => '400',
            'STATUS' => 'PENDING',
            'TXNID' => 'PTM_TXN_PEND_1',
            'ORDERID' => $ptmCtx['order_id'],
            'MID' => 'PTM_MID_1',
        ];

        $this->postSignedPaytmWebhook($pendPayload1)->assertStatus(200)->assertJsonPath('data.idempotent_replay', false);
        $this->postSignedPaytmWebhook($pendPayload2)->assertStatus(200)->assertJsonPath('data.idempotent_replay', true);

        $this->assertSame(
            1,
            SubscriptionPaymentEvent::where('payment_id', $ptmCtx['payment_id'])
                ->where('reason', 'Gateway webhook reported pending status')
                ->count()
        );
        $pendInbox = GatewayWebhookEventRecord::where('gateway_provider', PaymentGatewayConfig::PROVIDER_PAYTM)->firstOrFail();
        $this->assertSame(GatewayWebhookEventRecord::SOURCE_PAYLOAD_SHA256_FALLBACK, $pendInbox->event_id_source);
        $this->assertSame(2, $pendInbox->delivery_count);

        // Terminal failure replay via Razorpay event ID
        $rzpCtx = $this->initiateRazorpayCheckout('idem-wh-rzp-fail', 'order_rzp_fail_rep');
        $failPayload = [
            'event' => 'payment.failed',
            'payload' => [
                'payment' => [
                    'entity' => [
                        'id' => 'pay_rzp_fail_1',
                        'order_id' => $rzpCtx['order_id'],
                        'status' => 'failed',
                        'error_code' => 'BAD_REQUEST_ERROR',
                        'error_reason' => 'payment_failed',
                        'error_description' => 'Payment failed at bank',
                        'notes' => ['subscription_payment_id' => $rzpCtx['payment_id']],
                    ],
                ],
            ],
        ];
        $failHeaders = ['HTTP_X_RAZORPAY_EVENT_ID' => 'evt_rzp_fail_dup_1'];

        $this->postSignedRazorpayWebhook($failPayload, $failHeaders)->assertStatus(200)->assertJsonPath('data.idempotent_replay', false);
        $this->postSignedRazorpayWebhook($failPayload, $failHeaders)->assertStatus(200)->assertJsonPath('data.idempotent_replay', true);

        $this->assertSame(
            1,
            SubscriptionPaymentEvent::where('payment_id', $rzpCtx['payment_id'])
                ->where('to_status', SubscriptionPayment::STATUS_FAILED)
                ->count()
        );

        // Superseded Attempt #1 failure callback replayed via Paytm payload head.eventId
        $pair = $this->initiatePrimaryFallbackPair('idem-wh-sup-dup', 'ORDER_PTM_SUP_D1', 'order_rzp_sup_d2');
        $supPayload = [
            'head' => ['eventId' => 'ptm_evt_sup_001'],
            'orderId' => $pair['primary_order_id'],
            'txnId' => 'PTM_SUP_FAIL_1',
            'subscription_payment_id' => $pair['payment_id'],
            'amount_paise' => 19900,
            'currency' => 'INR',
            'status' => 'TXN_FAILURE',
            'failure_classification' => SubscriptionPaymentAttempt::FAILURE_CUSTOMER_DECLINED,
            'resultMsg' => 'Superseded failure',
        ];
        // Note: bindTestPrimaryAdapter ignores payload eventId, so orchestrator computes deterministic fallback hash; either way replay is idempotent
        $this->postSignedPaytmWebhook($supPayload)->assertStatus(200)->assertJsonPath('data.idempotent_replay', false);
        $this->postSignedPaytmWebhook($supPayload)->assertStatus(200)->assertJsonPath('data.idempotent_replay', true);

        $this->assertSame(
            1,
            SubscriptionPaymentEvent::where('payment_id', $pair['payment_id'])
                ->where('reason', 'Ignored failure webhook for superseded attempt while newer attempt remains viable')
                ->count()
        );
    }

    public function test_concurrent_duplicate_event_claim_enforces_unique_constraint_and_replays_cleanly(): void
    {
        $ctx = $this->initiateRazorpayCheckout('idem-wh-race-1', 'order_rzp_race_1');
        $payload = $this->buildRazorpayCapturedPayload($ctx['payment_id'], $ctx['order_id'], 'pay_rzp_race_1');
        $headers = ['HTTP_X_RAZORPAY_EVENT_ID' => 'evt_rzp_race_001'];

        // Request 1 commits COMPLETED row
        $this->postSignedRazorpayWebhook($payload, $headers)->assertStatus(200);

        // Database-level unique constraint prevents a duplicate claim row for (provider, gateway_event_id)
        $duplicateThrew = false;
        try {
            GatewayWebhookEventRecord::create([
                'gateway_provider' => PaymentGatewayConfig::PROVIDER_RAZORPAY,
                'gateway_event_id' => 'evt_rzp_race_001',
                'event_id_source' => GatewayWebhookEventRecord::SOURCE_PROVIDER_HEADER,
                'event_type' => 'WEBHOOK_VERIFIED',
                'payload_sha256' => str_repeat('a', 64),
                'processing_status' => GatewayWebhookEventRecord::STATUS_PROCESSING,
                'delivery_count' => 1,
                'first_seen_at' => now('UTC'),
                'last_seen_at' => now('UTC'),
            ]);
        } catch (QueryException) {
            $duplicateThrew = true;
        }
        $this->assertTrue($duplicateThrew, 'gwe_provider_event_unique must reject duplicate provider+event_id');

        // Delivery hitting unique-constraint contention falls through to locked read and replays cleanly
        $this->postSignedRazorpayWebhook($payload, $headers)
            ->assertStatus(200)
            ->assertJsonPath('data.idempotent_replay', true)
            ->assertJsonPath('data.payment_status', SubscriptionPayment::STATUS_VERIFIED);

        $this->assertSame(1, BusinessSubscription::where('business_id', 'BIZ-GW')->count());
    }

    public function test_distinct_event_ids_with_conflicting_payment_capture_references_return_409(): void
    {
        $ctx = $this->initiateRazorpayCheckout('idem-wh-diffcap-1', 'order_rzp_diffcap_1');

        $payload1 = $this->buildRazorpayCapturedPayload($ctx['payment_id'], $ctx['order_id'], 'pay_diffcap_A');
        $payload2 = $this->buildRazorpayCapturedPayload($ctx['payment_id'], $ctx['order_id'], 'pay_diffcap_B');

        $this->postSignedRazorpayWebhook($payload1, ['HTTP_X_RAZORPAY_EVENT_ID' => 'evt_rzp_diffcap_1'])
            ->assertStatus(200)
            ->assertJsonPath('data.payment_status', SubscriptionPayment::STATUS_VERIFIED);

        $this->postSignedRazorpayWebhook($payload2, ['HTTP_X_RAZORPAY_EVENT_ID' => 'evt_rzp_diffcap_2'])
            ->assertStatus(409)
            ->assertJsonPath('code', 'WEBHOOK_CONFLICT_ALREADY_VERIFIED');

        $payment = SubscriptionPayment::findOrFail($ctx['payment_id']);
        $this->assertSame('pay_diffcap_A', $payment->payment_reference);
        $attempt = SubscriptionPaymentAttempt::where('subscription_payment_id', $ctx['payment_id'])->firstOrFail();
        $this->assertCount(1, $attempt->gateway_response_payload['conflicting_captures'] ?? []);
        $this->assertSame(1, BusinessSubscription::where('business_id', 'BIZ-GW')->count());
    }

    public function test_invalid_webhook_signature_is_rejected_without_recording_inbox_row(): void
    {
        $ctx = $this->initiateRazorpayCheckout('idem-wh-badsig-1', 'order_rzp_badsig_1');
        $raw = json_encode($this->buildRazorpayCapturedPayload($ctx['payment_id'], $ctx['order_id']), JSON_THROW_ON_ERROR);

        $this->call('POST', '/api/v1/webhooks/payments/razorpay', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_RAZORPAY_SIGNATURE' => 'invalid-signature',
            'HTTP_X_RAZORPAY_EVENT_ID' => 'evt_rzp_badsig_1',
        ], $raw)->assertStatus(401);

        $this->assertSame(0, GatewayWebhookEventRecord::count());
    }

    public function test_processing_failure_marks_event_failed_and_retry_reclaims_cleanly(): void
    {
        $ctx = $this->initiateRazorpayCheckout('idem-wh-retry-1', 'order_rzp_retry_1');
        $payload = $this->buildRazorpayCapturedPayload($ctx['payment_id'], $ctx['order_id'], 'pay_rzp_retry_1');
        $headers = ['HTTP_X_RAZORPAY_EVENT_ID' => 'evt_rzp_retry_001'];

        $realPurchaseService = app(SubscriptionPurchaseService::class);
        $shouldFailOnce = true;
        $mock = \Mockery::mock($realPurchaseService)->makePartial();
        $mock->shouldReceive('verifyPaymentAndCreateEntitlementLocked')
            ->twice()
            ->andReturnUsing(function (...$args) use (&$shouldFailOnce, $realPurchaseService) {
                if ($shouldFailOnce) {
                    $shouldFailOnce = false;
                    throw new \RuntimeException('Simulated transient DB failure inside lock');
                }

                return $realPurchaseService->verifyPaymentAndCreateEntitlementLocked(...$args);
            });
        $this->app->instance(SubscriptionPurchaseService::class, $mock);

        // Rebuild orchestrator with mocked purchase service
        $this->app->forgetInstance(SubscriptionGatewayOrchestrator::class);

        $this->postSignedRazorpayWebhook($payload, $headers)->assertStatus(500);

        $failedRow = GatewayWebhookEventRecord::query()
            ->where('gateway_provider', PaymentGatewayConfig::PROVIDER_RAZORPAY)
            ->where('gateway_event_id', 'evt_rzp_retry_001')
            ->firstOrFail();
        $this->assertSame(GatewayWebhookEventRecord::STATUS_FAILED, $failedRow->processing_status);
        $this->assertSame(0, BusinessSubscription::where('business_id', 'BIZ-GW')->count());

        // Retry identical event ID + payload -> reclaims FAILED row & succeeds once without throwing
        $this->postSignedRazorpayWebhook($payload, $headers)
            ->assertStatus(200)
            ->assertJsonPath('data.processed', true)
            ->assertJsonPath('data.idempotent_replay', false)
            ->assertJsonPath('data.payment_status', SubscriptionPayment::STATUS_VERIFIED);

        $failedRow->refresh();
        $this->assertSame(GatewayWebhookEventRecord::STATUS_COMPLETED, $failedRow->processing_status);
        $this->assertSame(2, $failedRow->delivery_count);
        $this->assertSame(1, BusinessSubscription::where('business_id', 'BIZ-GW')->count());
    }

    public function test_paytm_adapter_event_id_extraction_rules_never_fall_back_to_payment_or_order_id(): void
    {
        $adapter = app(PaytmGatewayAdapter::class);

        // Undocumented headers or payload envelope fields such as head.requestId must NOT be treated as provider event identity
        $withRequestId = $adapter->parseWebhookPayload([
            'head' => ['requestId' => 'req_merchant_123', 'eventId' => 'ptm_evt_unverified'],
            'body' => ['mid' => 'PTM_MID_1', 'orderId' => 'ORD_1', 'txnId' => 'TXN_1', 'resultInfo' => ['resultStatus' => 'TXN_SUCCESS']],
        ], ['x-paytm-event-id' => 'custom_hdr_1']);
        $this->assertNull($withRequestId->gatewayEventId);
        $this->assertNull($withRequestId->eventIdSource);

        // Standard Paytm S2S callback returns null so orchestrator computes full-payload SHA-256 fallback
        $standardCallback = $adapter->parseWebhookPayload([
            'MID' => 'PTM_MID_1',
            'ORDERID' => 'ORD_1',
            'TXNID' => 'TXN_1',
            'STATUS' => 'TXN_SUCCESS',
            'TXNAMOUNT' => '199.00',
            'CURRENCY' => 'INR',
        ], []);
        $this->assertNull($standardCallback->gatewayEventId);
        $this->assertNull($standardCallback->eventIdSource);
    }

    public function test_razorpay_purchase_returns_signed_checkout_url_and_complete_verifies_hmac_and_reconciles(): void
    {
        $this->freshHttpFake([
            'https://api.razorpay.com/v1/orders' => Http::response(['id' => 'order_RZP_WEB_1', 'status' => 'created'], 200),
            'https://api.razorpay.com/v1/orders/order_RZP_WEB_1/payments' => Http::response([
                'items' => [[
                    'id' => 'pay_RZP_WEB_1',
                    'order_id' => 'order_RZP_WEB_1',
                    'status' => 'captured',
                    'amount' => (int) $this->plan->price_paise,
                    'currency' => (string) $this->plan->currency,
                ]],
            ], 200),
        ]);

        Sanctum::actingAs($this->owner);
        $res = $this->postJson('/api/v1/subscriptions/purchases', [
            'business_id' => 'BIZ-GW',
            'plan_id' => $this->plan->id,
            'idempotency_key' => 'idem-rzp-web-1',
        ])->assertStatus(201);

        $paymentId = (string) $res->json('data.payment.id');
        $checkoutUrl = (string) $res->json('data.checkout.checkout_url');
        $this->assertNotEmpty($checkoutUrl);
        $this->assertStringContainsString("/checkout/subscriptions/{$paymentId}", $checkoutUrl);
        $this->assertStringContainsString('signature=', $checkoutUrl);

        // Unsigned request must be rejected (403)
        $this->get("/checkout/subscriptions/{$paymentId}")->assertStatus(403);

        // Signed request renders Razorpay checkout page with order_id and signed completeUrl
        $page = $this->get($checkoutUrl)->assertStatus(200);
        $page->assertSee('order_RZP_WEB_1', false);
        $page->assertSee('rzp_key_1', false);

        // Extract completeUrl from rendered form action
        $html = $page->getContent();
        preg_match('/action="([^"]+)"/', $html, $matches);
        $this->assertNotEmpty($matches[1] ?? '');
        $completeUrl = html_entity_decode($matches[1], ENT_QUOTES);

        // Invalid signature does NOT reconcile or create subscription
        $this->post($completeUrl, [
            'razorpay_payment_id' => 'pay_RZP_WEB_1',
            'razorpay_order_id' => 'order_RZP_WEB_1',
            'razorpay_signature' => 'invalid_sig',
        ])->assertStatus(200)->assertSee('Invalid Razorpay payment signature');
        $this->assertSame(0, BusinessSubscription::where('business_id', 'BIZ-GW')->count());

        // Valid HMAC signature reconciles with Razorpay and creates subscription
        $validSig = hash_hmac('sha256', 'order_RZP_WEB_1|pay_RZP_WEB_1', 'rzp_sec_1');
        $this->post($completeUrl, [
            'razorpay_payment_id' => 'pay_RZP_WEB_1',
            'razorpay_order_id' => 'order_RZP_WEB_1',
            'razorpay_signature' => $validSig,
        ])->assertStatus(200)->assertSee('Payment verified');

        $this->assertSame(1, BusinessSubscription::where('business_id', 'BIZ-GW')->count());
        $this->assertSame(SubscriptionPayment::STATUS_VERIFIED, SubscriptionPayment::findOrFail($paymentId)->status);
    }

    public function test_scheduled_reconcile_command_verifies_stale_initiated_payments_and_skips_fresh_ones(): void
    {
        $this->freshHttpFake([
            'https://api.razorpay.com/v1/orders' => Http::sequence()
                ->push(['id' => 'order_RZP_STALE_1', 'status' => 'created'], 200)
                ->push(['id' => 'order_RZP_FRESH_2', 'status' => 'created'], 200),
            'https://api.razorpay.com/v1/orders/order_RZP_STALE_1/payments' => Http::response([
                'items' => [[
                    'id' => 'pay_RZP_STALE_1',
                    'order_id' => 'order_RZP_STALE_1',
                    'status' => 'captured',
                    'amount' => (int) $this->plan->price_paise,
                    'currency' => (string) $this->plan->currency,
                ]],
            ], 200),
        ]);

        Sanctum::actingAs($this->owner);

        $staleRes = $this->postJson('/api/v1/subscriptions/purchases', [
            'business_id' => 'BIZ-GW',
            'plan_id' => $this->plan->id,
            'idempotency_key' => 'idem-rzp-stale-cron-1',
        ])->assertStatus(201);
        $stalePaymentId = (string) $staleRes->json('data.payment.id');

        $freshRes = $this->postJson('/api/v1/subscriptions/purchases', [
            'business_id' => 'BIZ-GW',
            'plan_id' => $this->plan->id,
            'idempotency_key' => 'idem-rzp-fresh-cron-2',
        ])->assertStatus(201);
        $freshPaymentId = (string) $freshRes->json('data.payment.id');

        // Backdate only the first payment beyond --min-age=60s; leave second as newly initiated.
        $stalePayment = SubscriptionPayment::findOrFail($stalePaymentId);
        $stalePayment->created_at = now('UTC')->subMinutes(3);
        $stalePayment->save();

        $this->artisan('subscriptions:reconcile-pending-payments', [
            '--min-age' => 60,
            '--limit' => 20,
        ])
            ->expectsOutputToContain('scanned=1, verified=1, failed=0, pending=0, errors=0')
            ->assertExitCode(0);

        $this->assertSame(
            SubscriptionPayment::STATUS_VERIFIED,
            SubscriptionPayment::findOrFail($stalePaymentId)->status
        );
        $this->assertSame(
            SubscriptionPayment::STATUS_INITIATED,
            SubscriptionPayment::findOrFail($freshPaymentId)->status
        );
        $this->assertSame(
            1,
            BusinessSubscription::where('business_id', 'BIZ-GW')
                ->where('status', BusinessSubscription::STATUS_ACTIVE)
                ->count()
        );
    }
}
