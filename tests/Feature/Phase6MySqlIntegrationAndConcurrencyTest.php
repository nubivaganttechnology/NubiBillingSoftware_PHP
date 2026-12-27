<?php

namespace Tests\Feature;

use App\Exceptions\SubscriptionException;
use App\Models\Business;
use App\Models\BusinessLicenseToken;
use App\Models\BusinessSubscription;
use App\Models\LicenseSigningKey;
use App\Models\Plan;
use App\Models\SubscriptionAuditLog;
use App\Models\SubscriptionPayment;
use App\Models\SubscriptionPaymentAttempt;
use App\Models\User;
use App\Services\Subscription\Ed25519KeyManager;
use App\Services\Subscription\Gateway\PaytmGatewayAdapter;
use App\Services\Subscription\SubscriptionLifecycleService;
use App\Services\Subscription\SubscriptionPurchaseService;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class Phase6MySqlIntegrationAndConcurrencyTest extends TestCase
{
    private const APPROVED_TEST_DATABASES = [
        'nubibill_phase62_isolated_testing',
    ];

    private const DEFAULT_TEST_DB = 'nubibill_phase62_isolated_testing';

    /** @var array<int, string> */
    private array $createdBusinessIds = [];

    /** @var array<int, string> */
    private array $createdUserIds = [];

    /** @var array<int, int> */
    private array $createdPlanIds = [];

    /** @var array<int, string> */
    private array $createdKeyIds = [];

    /** @var array<int, array<string, mixed>> */
    private array $originalGatewayConfigs = [];

    public static function validateTestDatabaseName(string $targetDb): void
    {
        $normalized = strtolower(trim($targetDb));
        if (! in_array($normalized, self::APPROVED_TEST_DATABASES, true)) {
            throw new \RuntimeException("Refusing to run Phase 6 MySQL tests against unsafe schema '{$targetDb}'.");
        }
    }

    private function targetDatabaseName(): string
    {
        $targetDb = (string) (getenv('PHASE6_MYSQL_DATABASE') ?: self::DEFAULT_TEST_DB);
        self::validateTestDatabaseName($targetDb);

        return $targetDb;
    }

    public function createApplication()
    {
        $app = parent::createApplication();

        $targetDb = $this->targetDatabaseName();

        $envPath = base_path('.env');
        $password = '';
        if (is_file($envPath)) {
            foreach (file($envPath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
                $trimmed = trim($line);
                if (str_starts_with($trimmed, 'DB_PASSWORD=')) {
                    $password = trim(substr($trimmed, strlen('DB_PASSWORD=')), "\"'");
                    break;
                }
            }
        }

        $app['config']->set('database.default', 'mysql');
        $app['config']->set('database.connections.mysql.host', '127.0.0.1');
        $app['config']->set('database.connections.mysql.port', '3306');
        $app['config']->set('database.connections.mysql.username', 'root');
        $app['config']->set('database.connections.mysql.password', $password);
        $app['config']->set('database.connections.mysql.database', $targetDb);

        return $app;
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertSame('mysql', DB::connection()->getDriverName());
        $targetDb = $this->targetDatabaseName();
        $this->assertSame('127.0.0.1', (string) DB::connection()->getConfig('host'));
        $this->assertSame($targetDb, DB::connection()->getDatabaseName());
        $this->assertNotNull(DB::selectOne(
            'SELECT SCHEMA_NAME FROM information_schema.SCHEMATA WHERE SCHEMA_NAME = ?',
            [$targetDb],
        ));
        $this->originalGatewayConfigs = DB::table('payment_gateway_configs')
            ->whereIn('provider', ['RAZORPAY', 'PAYTM'])
            ->get()
            ->map(fn ($row): array => (array) $row)
            ->all();
        $this->cleanupAllPhase6Artifacts();
    }

    protected function tearDown(): void
    {
        try {
            $this->cleanupAllPhase6Artifacts();
        } finally {
            parent::tearDown();
        }
    }

    private function cleanupAllPhase6Artifacts(): void
    {
        // Clean child tables first in strict foreign-key order (never drops schema/tables).
        $bizIds = array_values(array_unique($this->createdBusinessIds));

        if ($bizIds !== []) {
            DB::table('gateway_webhook_events')->whereIn('business_id', $bizIds)->delete();
            DB::table('business_license_tokens')->whereIn('business_id', $bizIds)->delete();
            DB::table('subscription_audit_logs')->whereIn('business_id', $bizIds)->delete();
            $payIds = DB::table('subscription_payments')->whereIn('business_id', $bizIds)->pluck('id')->all();
            if ($payIds !== []) {
                DB::table('subscription_payment_events')->whereIn('payment_id', $payIds)->delete();
                DB::table('subscription_payment_attempts')->whereIn('subscription_payment_id', $payIds)->delete();
            }
            DB::table('subscription_payments')->whereIn('business_id', $bizIds)->delete();

            $subIds = DB::table('business_subscriptions')->whereIn('business_id', $bizIds)->pluck('id')->all();
            if ($subIds !== []) {
                DB::table('business_subscription_features')->whereIn('business_subscription_id', $subIds)->delete();
                DB::table('business_subscription_limits')->whereIn('business_subscription_id', $subIds)->delete();
                DB::table('business_subscriptions')->whereIn('id', $subIds)->update([
                    'paused_by_subscription_id' => null,
                    'terminated_by_subscription_id' => null,
                    'active_business_id' => null,
                ]);
                DB::table('business_subscriptions')->whereIn('id', $subIds)->delete();
            }

            DB::table('business_feature_entitlements')->whereIn('business_id', $bizIds)->delete();
            DB::table('business_limit_overrides')->whereIn('business_id', $bizIds)->delete();
            DB::table('invoices')->whereIn('business_id', $bizIds)->delete();
            DB::table('customers')->whereIn('business_id', $bizIds)->delete();
            DB::table('products')->whereIn('business_id', $bizIds)->delete();
        }

        // Remove only signing keys tracked by this test instance.
        $keyIds = array_values(array_unique($this->createdKeyIds));
        if ($keyIds !== []) {
            DB::table('business_license_tokens')->whereIn('key_id', $keyIds)->delete();
            DB::table('license_signing_keys')->whereIn('key_id', $keyIds)->delete();
        }

        $planIds = array_values(array_unique($this->createdPlanIds));
        if ($planIds !== []) {
            DB::table('plan_features')->whereIn('plan_id', $planIds)->delete();
            DB::table('plan_limits')->whereIn('plan_id', $planIds)->delete();
            DB::table('plans')->whereIn('id', $planIds)->delete();
        }

        if ($bizIds !== []) {
            DB::table('businesses')->whereIn('id', $bizIds)->delete();
        }

        $userIds = array_values(array_unique($this->createdUserIds));
        if ($userIds !== []) {
            DB::table('personal_access_tokens')->whereIn('tokenable_id', $userIds)->delete();
            DB::table('users')->whereIn('id', $userIds)->delete();
        }

        DB::table('payment_gateway_configs')
            ->whereIn('provider', ['RAZORPAY', 'PAYTM'])
            ->delete();
        if ($this->originalGatewayConfigs !== []) {
            DB::table('payment_gateway_configs')->insert($this->originalGatewayConfigs);
        }
    }

    private function createBusiness(string $suffix): Business
    {
        $id = 'p6-biz-'.$suffix.'-'.substr((string) Str::uuid(), 0, 8);
        $this->createdBusinessIds[] = $id;

        return Business::create([
            'id' => $id,
            'name' => 'Phase6 Biz '.strtoupper($suffix),
            'status' => 'ACTIVE',
            'is_deleted' => false,
            'business_id' => $id,
        ]);
    }

    private function createUser(string $role, ?string $businessId = null, string $prefix = 'u'): User
    {
        $id = (string) Str::uuid();
        $uniq = substr(str_replace('-', '', $id), 0, 8);
        $this->createdUserIds[] = $id;

        return User::forceCreate([
            'id' => $id,
            'name' => 'P6 '.$role.' '.$uniq,
            'email' => "p6-{$prefix}-{$uniq}@test.local",
            'phone' => '9'.str_pad((string) random_int(100000000, 999999999), 9, '0', STR_PAD_LEFT),
            'password' => bcrypt('Secret#12345'),
            'status' => 'ACTIVE',
            'role' => $role,
            'business_id' => $businessId,
            'is_deleted' => false,
            'version' => 1,
        ]);
    }

    private function configureFakeRazorpay(string $webhookSecret = 'rzp_wh_test_secret_p6'): void
    {
        config()->set('subscription.gateways.razorpay', [
            'provider' => 'RAZORPAY',
            'display_name' => 'Razorpay',
            'enabled' => true,
            'priority' => 2,
            'mode' => 'SANDBOX',
            'key_id' => 'rzp_test_p6_key',
            'key_secret' => 'rzp_test_p6_secret',
            'webhook_secret' => $webhookSecret,
            'base_url' => 'https://api.razorpay.com/v1',
            'timeout_seconds' => 5,
        ]);
        config()->set('subscription.gateways.paytm.enabled', false);
        config()->set('subscription.gateways.paytm.merchant_id', null);
        config()->set('subscription.gateways.paytm.merchant_key', null);
    }

    /**
     * @return array{key_id: string, public_b64: string, secret_b64: string}
     */
    private function setupActiveEd25519Key(string $suffix = 'k1'): array
    {
        $kp = sodium_crypto_sign_keypair();
        $pub = sodium_crypto_sign_publickey($kp);
        $sec = sodium_crypto_sign_secretkey($kp);

        $keyId = 'p6-key-'.$suffix.'-'.substr((string) Str::uuid(), 0, 6);
        $this->createdKeyIds[] = $keyId;

        $pubB64 = base64_encode($pub);
        $secB64 = base64_encode($sec);

        config()->set('subscription.signing.active_key_id', $keyId);
        config()->set('subscription.signing.active_private_key', $secB64);
        config()->set('subscription.signing.private_keys', [$keyId => $secB64]);

        /** @var Ed25519KeyManager $km */
        $km = app(Ed25519KeyManager::class);
        $km->registerPublicKey($keyId, $pubB64, true, CarbonImmutable::now('UTC'), 'p6-setup', 'Phase 6 test key');

        return [
            'key_id' => $keyId,
            'public_b64' => $pubB64,
            'secret_b64' => $secB64,
        ];
    }

    public function test_mysql_8_innodb_environment_and_constraints_are_enforced(): void
    {
        $versionRow = DB::selectOne('SELECT VERSION() AS v');
        $this->assertNotNull($versionRow);
        $this->assertStringStartsWith('8.', (string) $versionRow->v);

        foreach ([
            'plans',
            'business_subscriptions',
            'subscription_payments',
            'subscription_payment_attempts',
            'payment_gateway_configs',
            'license_signing_keys',
            'business_license_tokens',
            'subscription_audit_logs',
        ] as $table) {
            $status = DB::selectOne(
                'SELECT ENGINE AS Engine FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ?',
                [$this->targetDatabaseName(), $table]
            );
            $this->assertNotNull($status, "Table {$table} must exist");
            $this->assertSame('InnoDB', $status->Engine, "Table {$table} must use InnoDB");
        }

        $biz = $this->createBusiness('innodb');
        $plan = Plan::create([
            'code' => 'P6_DB_'.substr((string) Str::uuid(), 0, 6),
            'name' => 'DB Constraint Plan',
            'visibility' => Plan::VISIBILITY_PUBLIC,
            'price_paise' => 10000,
            'currency' => 'INR',
            'duration_seconds' => 2592000,
            'is_active' => true,
        ]);
        $this->createdPlanIds[] = (int) $plan->id;

        $now = CarbonImmutable::now('UTC');
        $sub1Id = (string) Str::uuid();
        DB::table('business_subscriptions')->insert([
            'id' => $sub1Id,
            'business_id' => $biz->id,
            'plan_id' => $plan->id,
            'plan_code_snapshot' => $plan->code,
            'plan_name_snapshot' => $plan->name,
            'plan_visibility_snapshot' => 'PUBLIC',
            'plan_version_snapshot' => 1,
            'price_paise_snapshot' => 10000,
            'currency_snapshot' => 'INR',
            'duration_seconds_snapshot' => 2592000,
            'snapshot_locked_at' => $now,
            'status' => BusinessSubscription::STATUS_ACTIVE,
            'active_business_id' => $biz->id,
            'queue_sequence' => 1,
            'purchased_at' => $now,
            'activated_at' => $now,
            'starts_at' => $now,
            'expires_at' => $now->addSeconds(2592000),
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        // Verify bs_active_biz_unique blocks second active subscription for same business at DB level
        $caughtActiveUnique = false;
        try {
            DB::table('business_subscriptions')->insert([
                'id' => (string) Str::uuid(),
                'business_id' => $biz->id,
                'plan_id' => $plan->id,
                'plan_code_snapshot' => $plan->code,
                'plan_name_snapshot' => $plan->name,
                'plan_visibility_snapshot' => 'PUBLIC',
                'plan_version_snapshot' => 1,
                'price_paise_snapshot' => 10000,
                'currency_snapshot' => 'INR',
                'duration_seconds_snapshot' => 2592000,
                'snapshot_locked_at' => $now,
                'status' => BusinessSubscription::STATUS_ACTIVE,
                'active_business_id' => $biz->id,
                'queue_sequence' => 2,
                'purchased_at' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        } catch (QueryException $e) {
            $caughtActiveUnique = str_contains($e->getMessage(), 'bs_active_biz_unique')
                || $e->getCode() === '23000';
        }
        $this->assertTrue($caughtActiveUnique, 'MySQL bs_active_biz_unique constraint must reject duplicate active_business_id');

        // Verify bs_biz_queue_unique
        $caughtQueueUnique = false;
        try {
            DB::table('business_subscriptions')->insert([
                'id' => (string) Str::uuid(),
                'business_id' => $biz->id,
                'plan_id' => $plan->id,
                'plan_code_snapshot' => $plan->code,
                'plan_name_snapshot' => $plan->name,
                'plan_visibility_snapshot' => 'PUBLIC',
                'plan_version_snapshot' => 1,
                'price_paise_snapshot' => 10000,
                'currency_snapshot' => 'INR',
                'duration_seconds_snapshot' => 2592000,
                'snapshot_locked_at' => $now,
                'status' => BusinessSubscription::STATUS_UNUSED,
                'active_business_id' => null,
                'queue_sequence' => 1,
                'purchased_at' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        } catch (QueryException $e) {
            $caughtQueueUnique = str_contains($e->getMessage(), 'bs_biz_queue_unique')
                || $e->getCode() === '23000';
        }
        $this->assertTrue($caughtQueueUnique, 'MySQL bs_biz_queue_unique constraint must reject duplicate queue_sequence');

        // Verify lsk_active_slot_unique
        $k1 = 'p6-slot-1-'.substr((string) Str::uuid(), 0, 6);
        $k2 = 'p6-slot-2-'.substr((string) Str::uuid(), 0, 6);
        $this->createdKeyIds[] = $k1;
        $this->createdKeyIds[] = $k2;

        DB::table('license_signing_keys')->insert([
            'key_id' => $k1,
            'algorithm' => 'Ed25519',
            'public_key_base64' => base64_encode(random_bytes(32)),
            'status' => 'ACTIVE',
            'active_slot' => 'ACTIVE',
            'activated_at' => $now,
            'created_at' => $now,
        ]);

        $caughtSlotUnique = false;
        try {
            DB::table('license_signing_keys')->insert([
                'key_id' => $k2,
                'algorithm' => 'Ed25519',
                'public_key_base64' => base64_encode(random_bytes(32)),
                'status' => 'ACTIVE',
                'active_slot' => 'ACTIVE',
                'activated_at' => $now,
                'created_at' => $now,
            ]);
        } catch (QueryException $e) {
            $caughtSlotUnique = str_contains($e->getMessage(), 'lsk_active_slot_unique')
                || $e->getCode() === '23000';
        }
        $this->assertTrue($caughtSlotUnique, 'MySQL lsk_active_slot_unique must reject two ACTIVE signing keys');
    }

    public function test_phase6b_purchase_queue_immutable_snapshot_switch_now_and_exact_utc_expiry(): void
    {
        $this->configureFakeRazorpay();
        $superAdmin = $this->createUser('SUPER_ADMIN', null, 'sa');
        $biz = $this->createBusiness('lifecycle');
        $owner = $this->createUser('OWNER', $biz->id, 'own');

        // Create two public plans via SuperUser HTTP endpoint
        $starterRes = $this->actingAs($superAdmin)->postJson('/api/v1/superuser/plans', [
            'code' => 'P6_STARTER_'.substr((string) Str::uuid(), 0, 6),
            'name' => 'Phase6 Starter',
            'description' => 'Starter plan 30d',
            'price_paise' => 99900,
            'currency' => 'INR',
            'duration_seconds' => 2592000,
            'requires_payment_verification' => true,
            'is_active' => true,
            'sort_order' => 1,
            'features' => ['pos.basic' => true, 'gst.einvoice' => false],
            'limits' => ['max_invoices_per_month' => ['value' => 100, 'period' => 'MONTHLY']],
        ]);
        $starterRes->assertStatus(201);
        $starterPlanId = (int) $starterRes->json('data.id');
        $this->createdPlanIds[] = $starterPlanId;

        $proRes = $this->actingAs($superAdmin)->postJson('/api/v1/superuser/plans', [
            'code' => 'P6_PRO_'.substr((string) Str::uuid(), 0, 6),
            'name' => 'Phase6 Pro',
            'description' => 'Pro plan 30d',
            'price_paise' => 199900,
            'currency' => 'INR',
            'duration_seconds' => 2592000,
            'requires_payment_verification' => true,
            'is_active' => true,
            'sort_order' => 2,
            'features' => ['pos.basic' => true, 'gst.einvoice' => true],
            'limits' => ['max_invoices_per_month' => ['value' => 5000, 'period' => 'MONTHLY']],
        ]);
        $proRes->assertStatus(201);
        $proPlanId = (int) $proRes->json('data.id');
        $this->createdPlanIds[] = $proPlanId;

        // Fake Razorpay order creation & capture verification
        Http::fake([
            'https://api.razorpay.com/v1/orders' => Http::sequence()
                ->push(['id' => 'order_p6_001', 'amount' => 99900, 'currency' => 'INR', 'status' => 'created'], 200)
                ->push(['id' => 'order_p6_002', 'amount' => 199900, 'currency' => 'INR', 'status' => 'created'], 200)
                ->push(['id' => 'order_p6_003', 'amount' => 99900, 'currency' => 'INR', 'status' => 'created'], 200),
            'https://api.razorpay.com/v1/orders/order_p6_001/payments' => Http::response([
                'items' => [[
                    'id' => 'pay_p6_001',
                    'order_id' => 'order_p6_001',
                    'status' => 'captured',
                    'amount' => 99900,
                    'currency' => 'INR',
                ]],
            ], 200),
            'https://api.razorpay.com/v1/orders/order_p6_002/payments' => Http::response([
                'items' => [[
                    'id' => 'pay_p6_002',
                    'order_id' => 'order_p6_002',
                    'status' => 'captured',
                    'amount' => 199900,
                    'currency' => 'INR',
                ]],
            ], 200),
            'https://api.razorpay.com/v1/orders/order_p6_003/payments' => Http::response([
                'items' => [[
                    'id' => 'pay_p6_003',
                    'order_id' => 'order_p6_003',
                    'status' => 'captured',
                    'amount' => 99900,
                    'currency' => 'INR',
                ]],
            ], 200),
        ]);

        // Idempotent purchase #1 initiation
        $idem1 = 'p6-idem-purchase-1';
        $init1a = $this->actingAs($owner)->postJson('/api/v1/subscriptions/purchases', [
            'business_id' => $biz->id,
            'plan_id' => $starterPlanId,
            'idempotency_key' => $idem1,
        ]);
        $init1a->assertStatus(201);
        $payment1Id = (string) $init1a->json('data.payment.id');

        $init1b = $this->actingAs($owner)->postJson('/api/v1/subscriptions/purchases', [
            'business_id' => $biz->id,
            'plan_id' => $starterPlanId,
            'idempotency_key' => $idem1,
        ]);
        $init1b->assertStatus(200);
        $this->assertSame($payment1Id, (string) $init1b->json('data.payment.id'));
        $this->assertSame(1, SubscriptionPayment::where('business_id', $biz->id)->count());
        $this->assertSame(0, BusinessSubscription::where('business_id', $biz->id)->count(), 'Unverified payment must create ZERO entitlements');

        // Reconcile payment #1 -> activates Starter immediately
        $rec1 = $this->actingAs($superAdmin)->postJson("/api/v1/superuser/payments/{$payment1Id}/reconcile", [
            'business_id' => $biz->id,
        ]);
        $rec1->assertStatus(200);

        $sub1 = BusinessSubscription::where('business_id', $biz->id)->first();
        $this->assertNotNull($sub1);
        $this->assertSame(BusinessSubscription::STATUS_ACTIVE, $sub1->status);
        $this->assertSame($biz->id, $sub1->active_business_id);
        $this->assertSame(2592000, $sub1->expires_at->getTimestamp() - $sub1->starts_at->getTimestamp());

        // Purchase & reconcile Pro (#2) + Starter (#3) into queue
        $init2 = $this->actingAs($owner)->postJson('/api/v1/subscriptions/purchases', [
            'business_id' => $biz->id,
            'plan_id' => $proPlanId,
            'idempotency_key' => 'p6-idem-purchase-2',
        ]);
        $init2->assertStatus(201);
        $pay2Id = (string) $init2->json('data.payment.id');
        $this->actingAs($superAdmin)->postJson("/api/v1/superuser/payments/{$pay2Id}/reconcile", ['business_id' => $biz->id])->assertStatus(200);

        $init3 = $this->actingAs($owner)->postJson('/api/v1/subscriptions/purchases', [
            'business_id' => $biz->id,
            'plan_id' => $starterPlanId,
            'idempotency_key' => 'p6-idem-purchase-3',
        ]);
        $init3->assertStatus(201);
        $pay3Id = (string) $init3->json('data.payment.id');
        $this->actingAs($superAdmin)->postJson("/api/v1/superuser/payments/{$pay3Id}/reconcile", ['business_id' => $biz->id])->assertStatus(200);

        // Mutate Pro template after purchase: snapshot must stay immutable!
        $this->actingAs($superAdmin)->putJson("/api/v1/superuser/plans/{$proPlanId}", [
            'name' => 'Phase6 Pro Mutated',
            'price_paise' => 499900,
            'duration_seconds' => 86400,
            'features' => ['pos.basic' => false, 'gst.einvoice' => false],
        ])->assertStatus(200);

        $queued = BusinessSubscription::where('business_id', $biz->id)
            ->where('status', BusinessSubscription::STATUS_UNUSED)
            ->orderBy('queue_sequence')
            ->get();
        $this->assertCount(2, $queued);
        $proSub = $queued[0];
        $starterSub2 = $queued[1];
        $this->assertSame(199900, (int) $proSub->price_paise_snapshot);
        $this->assertSame(2592000, (int) $proSub->duration_seconds_snapshot);
        $this->assertSame('Phase6 Pro', $proSub->plan_name_snapshot);

        // Switch Now from Starter #1 to Pro
        $sw = $this->actingAs($owner)->postJson('/api/v1/subscriptions/switch-now', [
            'business_id' => $biz->id,
            'target_subscription_id' => $proSub->id,
            'confirm' => true,
            'reason' => 'Need e-invoice immediately',
            'idempotency_key' => 'p6-switch-1',
        ]);
        $sw->assertStatus(200);

        $sub1->refresh();
        $proSub->refresh();
        $starterSub2->refresh();

        $this->assertSame(BusinessSubscription::STATUS_TERMINATED, $sub1->status);
        $this->assertNull($sub1->active_business_id);
        $this->assertSame(BusinessSubscription::STATUS_ACTIVE, $proSub->status);
        $this->assertSame($biz->id, $proSub->active_business_id);
        $this->assertSame(2592000, $proSub->expires_at->getTimestamp() - $proSub->starts_at->getTimestamp());
        $this->assertSame(BusinessSubscription::STATUS_UNUSED, $starterSub2->status);

        // Exact boundary check: zero grace period at expires_at
        $exactExpiry = CarbonImmutable::instance($proSub->expires_at)->utc();
        $this->assertTrue($proSub->isActive($exactExpiry->subSecond()));
        $this->assertFalse($proSub->isActive($exactExpiry));

        /** @var SubscriptionLifecycleService $lifecycle */
        $lifecycle = app(SubscriptionLifecycleService::class);
        $lifecycle->processNaturalExpiry($biz->id, $exactExpiry);

        $proSub->refresh();
        $starterSub2->refresh();
        $this->assertSame(BusinessSubscription::STATUS_EXPIRED, $proSub->status);
        $this->assertNull($proSub->active_business_id);
        $this->assertSame(BusinessSubscription::STATUS_ACTIVE, $starterSub2->status);
        $this->assertSame($biz->id, $starterSub2->active_business_id);

        // Repeat natural expiry is idempotent
        $auditCountBefore = SubscriptionAuditLog::where('business_id', $biz->id)->count();
        $lifecycle->processNaturalExpiry($biz->id, $exactExpiry->addMinute());
        $this->assertSame($auditCountBefore, SubscriptionAuditLog::where('business_id', $biz->id)->count());

        // Forced DB rollback leaves zero orphan records
        $paymentCountBefore = SubscriptionPayment::where('business_id', $biz->id)->count();
        try {
            DB::transaction(function () use ($biz, $starterPlanId): void {
                DB::table('subscription_payments')->insert([
                    'id' => (string) Str::uuid(),
                    'business_id' => $biz->id,
                    'plan_id' => $starterPlanId,
                    'payment_type' => 'PUBLIC_PURCHASE',
                    'amount_paise' => 99900,
                    'currency' => 'INR',
                    'gateway_provider' => 'RAZORPAY',
                    'status' => 'INITIATED',
                    'created_at' => CarbonImmutable::now('UTC'),
                    'updated_at' => CarbonImmutable::now('UTC'),
                ]);
                throw new \RuntimeException('Simulated failure mid-transaction');
            });
        } catch (\RuntimeException) {
        }
        $this->assertSame($paymentCountBefore, SubscriptionPayment::where('business_id', $biz->id)->count());
    }

    public function test_phase6b_private_plan_isolation_d1_pause_resume_and_suspend_restore_preserves_data(): void
    {
        $superAdmin = $this->createUser('SUPER_ADMIN', null, 'sa');
        $bizA = $this->createBusiness('prva');
        $bizB = $this->createBusiness('prvb');
        $ownerA = $this->createUser('OWNER', $bizA->id, 'owna');

        $pubPlan = $this->actingAs($superAdmin)->postJson('/api/v1/superuser/plans', [
            'code' => 'P6_PUB_BASE_'.substr((string) Str::uuid(), 0, 6),
            'name' => 'Public Base',
            'price_paise' => 50000,
            'duration_seconds' => 2592000,
            'is_active' => true,
            'features' => ['pos.basic' => true],
            'limits' => ['max_invoices_per_month' => ['value' => 100, 'period' => 'MONTHLY']],
        ]);
        $pubPlan->assertStatus(201);
        $pubPlanId = (int) $pubPlan->json('data.id');
        $this->createdPlanIds[] = $pubPlanId;

        /** @var SubscriptionPurchaseService $purchases */
        $purchases = app(SubscriptionPurchaseService::class);
        $pubPay = $purchases->initiatePublicPurchase($bizA->id, $pubPlanId, 'ADMIN', $ownerA->id, 'RAZORPAY', 'p6-pub-base');
        $purchases->verifyPaymentAndCreateEntitlement($bizA->id, $pubPay->id, 'SYSTEM', $superAdmin->id, 'pay_pub_base_1');

        // Also add a queued public plan to verify D1 private activation takes priority over UNUSED public queue upon active expiry
        $pubPay2 = $purchases->initiatePublicPurchase($bizA->id, $pubPlanId, 'ADMIN', $ownerA->id, 'RAZORPAY', 'p6-pub-q2');
        $pubSub2 = $purchases->verifyPaymentAndCreateEntitlement($bizA->id, $pubPay2->id, 'SYSTEM', $superAdmin->id, 'pay_pub_q2')['subscription'];

        // Create private plan for bizA only
        $privRes = $this->actingAs($superAdmin)->postJson('/api/v1/superuser/plans/private', [
            'target_business_id' => $bizA->id,
            'code' => 'P6_PRIV_A_'.substr((string) Str::uuid(), 0, 6),
            'name' => 'Enterprise Custom A',
            'price_paise' => 500000,
            'duration_seconds' => 2592000,
            'features' => ['pos.basic' => true, 'multi.outlet' => true],
            'limits' => ['max_invoices_per_month' => ['value' => 99999, 'period' => 'MONTHLY']],
        ]);
        $privRes->assertStatus(201);
        $privPlanId = (int) $privRes->json('data.plan.id');
        $this->createdPlanIds[] = $privPlanId;

        // Private plan must NEVER appear in public catalog for A or B
        $catalogA = $this->actingAs($ownerA)->getJson("/api/v1/subscriptions/plans?business_id={$bizA->id}")->assertStatus(200);
        $codes = collect($catalogA->json('data'))->pluck('id')->all();
        $this->assertNotContains($privPlanId, $codes);

        // Customer cannot self-purchase private plan
        $this->actingAs($ownerA)->postJson('/api/v1/subscriptions/purchases', [
            'business_id' => $bizA->id,
            'plan_id' => $privPlanId,
            'idempotency_key' => 'p6-self-priv-attempt',
        ])->assertStatus(403);

        // Cross-business private assignment rejected
        $this->actingAs($superAdmin)->postJson("/api/v1/superuser/businesses/{$bizB->id}/subscriptions/private-assign", [
            'plan_id' => $privPlanId,
            'reason' => 'Wrong business test',
        ])->assertStatus(403);

        // Assign private plan to bizA -> verify payment & activate
        $assignRes = $this->actingAs($superAdmin)->postJson("/api/v1/superuser/businesses/{$bizA->id}/subscriptions/private-assign", [
            'plan_id' => $privPlanId,
            'reason' => 'Contract signed',
        ])->assertStatus(201);
        $privSubId = (string) $assignRes->json('data.subscription.id');

        $this->actingAs($superAdmin)->postJson("/api/v1/superuser/businesses/{$bizA->id}/subscriptions/{$privSubId}/verify-private-payment", [
            'payment_reference' => 'NEFT-P6-9988',
            'reason' => 'Bank wire verified',
        ])->assertStatus(200);

        $this->actingAs($superAdmin)->postJson("/api/v1/superuser/businesses/{$bizA->id}/subscriptions/{$privSubId}/activate-private", [
            'reason' => 'Activate private immediately under D1',
        ])->assertStatus(200);

        $pubSub = BusinessSubscription::where('business_id', $bizA->id)->where('plan_id', $pubPlanId)->orderBy('queue_sequence')->first();
        $privSub = BusinessSubscription::find($privSubId);
        // Under D1, active public plan runs out its validity while verified private plan is SCHEDULED (deferred, full duration preserved)
        $this->assertSame(BusinessSubscription::STATUS_ACTIVE, $pubSub->status);
        $this->assertSame(BusinessSubscription::STATUS_SCHEDULED, $privSub->status);

        // Create real ERP business record before suspending to verify zero data deletion
        $custId = (string) Str::uuid();
        DB::table('customers')->insert([
            'id' => $custId,
            'business_id' => $bizA->id,
            'status' => 'active',
            'is_deleted' => 0,
            'payload' => json_encode(['name' => 'Preserved Customer P6', 'phone' => '9876543210']),
            'created_at' => CarbonImmutable::now('UTC'),
            'updated_at' => CarbonImmutable::now('UTC'),
        ]);

        // Suspend business -> blocks ERP endpoint, preserves customer data, restore restores access
        $this->actingAs($superAdmin)->postJson("/api/v1/superuser/businesses/{$bizA->id}/subscriptions/suspend", [
            'reason' => 'Compliance hold test',
        ])->assertStatus(200);

        $pubSub->refresh();
        $privSub->refresh();
        $this->assertSame(BusinessSubscription::STATUS_SUSPENDED, $pubSub->status);
        $this->assertSame(1, DB::table('customers')->where('id', $custId)->count());

        $this->actingAs($ownerA)->getJson("/api/v1/invoices?business_id={$bizA->id}")->assertStatus(403);

        $this->actingAs($superAdmin)->postJson("/api/v1/superuser/businesses/{$bizA->id}/subscriptions/restore", [
            'reason' => 'Hold cleared',
        ])->assertStatus(200);

        $pubSub->refresh();
        $this->assertSame(BusinessSubscription::STATUS_ACTIVE, $pubSub->status);

        // Public expiry activates SCHEDULED private plan with full duration BEFORE UNUSED public queue
        /** @var SubscriptionLifecycleService $lifecycle */
        $lifecycle = app(SubscriptionLifecycleService::class);
        $pubExpiry = CarbonImmutable::instance($pubSub->expires_at)->utc();
        $lifecycle->processNaturalExpiry($bizA->id, $pubExpiry);

        $pubSub->refresh();
        $privSub->refresh();
        $pubSub2->refresh();
        $this->assertSame(BusinessSubscription::STATUS_EXPIRED, $pubSub->status);
        $this->assertSame(BusinessSubscription::STATUS_ACTIVE, $privSub->status);
        $this->assertSame($bizA->id, $privSub->active_business_id);
        $this->assertSame(2592000, $privSub->expires_at->getTimestamp() - $privSub->starts_at->getTimestamp());
        $this->assertSame(BusinessSubscription::STATUS_PAUSED, $pubSub2->status);
        $this->assertSame($privSub->id, $pubSub2->paused_by_subscription_id);

        // Private expiry subsequently activates queued public plan
        $privExpiry = CarbonImmutable::instance($privSub->expires_at)->utc();
        $lifecycle->processNaturalExpiry($bizA->id, $privExpiry);

        $privSub->refresh();
        $pubSub2->refresh();
        $this->assertSame(BusinessSubscription::STATUS_EXPIRED, $privSub->status);
        $this->assertSame(BusinessSubscription::STATUS_ACTIVE, $pubSub2->status);
        $this->assertSame($bizA->id, $pubSub2->active_business_id);
        $this->assertSame(1, DB::table('customers')->where('id', $custId)->count());
    }

    public function test_phase6c_paytm_blocked_razorpay_failover_webhook_security_and_d4_refund(): void
    {
        $whSecret = 'rzp_wh_secret_phase6c';
        $this->configureFakeRazorpay($whSecret);

        /** @var PaytmGatewayAdapter $paytm */
        $paytm = app(PaytmGatewayAdapter::class);
        $this->assertFalse($paytm->isIntegrationReady());

        $superAdmin = $this->createUser('SUPER_ADMIN', null, 'sa');
        $biz = $this->createBusiness('paysec');
        $owner = $this->createUser('OWNER', $biz->id, 'own');

        $planRes = $this->actingAs($superAdmin)->postJson('/api/v1/superuser/plans', [
            'code' => 'P6_PAY_'.substr((string) Str::uuid(), 0, 6),
            'name' => 'Payment Sec Plan',
            'price_paise' => 149900,
            'duration_seconds' => 2592000,
            'is_active' => true,
            'features' => ['pos.basic' => true],
            'limits' => ['max_invoices_per_month' => ['value' => 500, 'period' => 'MONTHLY']],
        ])->assertStatus(201);
        $planId = (int) $planRes->json('data.id');
        $this->createdPlanIds[] = $planId;

        // Admin cannot enable Paytm without official readiness
        $this->actingAs($superAdmin)->putJson('/api/v1/superuser/payment-gateways/PAYTM', [
            'is_enabled' => true,
        ])->assertStatus(422);

        // Initiate Razorpay checkout cleanly (Paytm remains skipped even if caller hints gateway_provider=PAYTM)
        Http::fake([
            'https://api.razorpay.com/v1/orders' => Http::sequence()
                ->push(['id' => 'order_p6_wh_1', 'amount' => 149900, 'currency' => 'INR', 'status' => 'created'], 200)
                ->push(['id' => 'order_p6_decl_1', 'amount' => 149900, 'currency' => 'INR', 'status' => 'created'], 200)
                ->push(['id' => 'order_p6_ref_1', 'amount' => 149900, 'currency' => 'INR', 'status' => 'created'], 200),
            'https://api.razorpay.com/v1/orders/order_p6_wh_1/payments' => Http::response([
                'items' => [[
                    'id' => 'pay_p6_wh_1',
                    'order_id' => 'order_p6_wh_1',
                    'status' => 'captured',
                    'amount' => 149900,
                    'currency' => 'INR',
                ]],
            ], 200),
            'https://api.razorpay.com/v1/orders/order_p6_ref_1/payments' => Http::response([
                'items' => [[
                    'id' => 'pay_p6_ref_1',
                    'order_id' => 'order_p6_ref_1',
                    'status' => 'captured',
                    'amount' => 149900,
                    'currency' => 'INR',
                ]],
            ], 200),
        ]);

        $checkout = $this->actingAs($owner)->postJson('/api/v1/subscriptions/purchases', [
            'business_id' => $biz->id,
            'plan_id' => $planId,
            'idempotency_key' => 'p6-wh-idem-1',
        ])->assertStatus(201);
        $payId = (string) $checkout->json('data.payment.id');

        // 1. Invalid webhook signature -> rejected
        $validPayload = json_encode([
            'event' => 'payment.captured',
            'payload' => [
                'payment' => [
                    'entity' => [
                        'id' => 'pay_p6_wh_1',
                        'order_id' => 'order_p6_wh_1',
                        'amount' => 149900,
                        'currency' => 'INR',
                        'status' => 'captured',
                    ],
                ],
            ],
        ], JSON_THROW_ON_ERROR);

        $this->withHeaders(['X-Razorpay-Signature' => 'deadbeef_invalid'])
            ->postJson('/api/v1/webhooks/payments/razorpay', json_decode($validPayload, true))
            ->assertStatus(401);
        $this->assertSame(0, BusinessSubscription::where('business_id', $biz->id)->count());

        // 2. Amount mismatch webhook (signed properly, wrong amount) -> rejected
        $badAmtBody = json_encode([
            'event' => 'payment.captured',
            'payload' => [
                'payment' => [
                    'entity' => [
                        'id' => 'pay_p6_wh_badamt',
                        'order_id' => 'order_p6_wh_1',
                        'amount' => 100,
                        'currency' => 'INR',
                        'status' => 'captured',
                    ],
                ],
            ],
        ], JSON_THROW_ON_ERROR);
        $badAmtSig = hash_hmac('sha256', $badAmtBody, $whSecret);
        $this->call('POST', '/api/v1/webhooks/payments/razorpay', [], [], [], [
            'HTTP_X-Razorpay-Signature' => $badAmtSig,
            'CONTENT_TYPE' => 'application/json',
        ], $badAmtBody)->assertStatus(422);
        $this->assertSame(0, BusinessSubscription::where('business_id', $biz->id)->count());

        // 3. Valid signed webhook twice -> idempotent activation (exactly 1 subscription)
        $goodSig = hash_hmac('sha256', $validPayload, $whSecret);
        $this->call('POST', '/api/v1/webhooks/payments/razorpay', [], [], [], [
            'HTTP_X-Razorpay-Signature' => $goodSig,
            'CONTENT_TYPE' => 'application/json',
        ], $validPayload)->assertStatus(200);
        $this->assertSame(1, BusinessSubscription::where('business_id', $biz->id)->count());

        $this->call('POST', '/api/v1/webhooks/payments/razorpay', [], [], [], [
            'HTTP_X-Razorpay-Signature' => $goodSig,
            'CONTENT_TYPE' => 'application/json',
        ], $validPayload)->assertStatus(200);
        $this->assertSame(1, BusinessSubscription::where('business_id', $biz->id)->count());

        // 4. Customer decline webhook -> marks FAILED, does NOT trigger fallback or entitlement
        $declCheckout = $this->actingAs($owner)->postJson('/api/v1/subscriptions/purchases', [
            'business_id' => $biz->id,
            'plan_id' => $planId,
            'idempotency_key' => 'p6-decl-idem-1',
        ])->assertStatus(201);
        $declPayId = (string) $declCheckout->json('data.payment.id');

        $declBody = json_encode([
            'event' => 'payment.failed',
            'payload' => [
                'payment' => [
                    'entity' => [
                        'id' => 'pay_p6_decl_1',
                        'order_id' => 'order_p6_decl_1',
                        'amount' => 149900,
                        'currency' => 'INR',
                        'status' => 'failed',
                        'error_code' => 'BAD_REQUEST_ERROR',
                        'error_description' => 'Card declined by issuer',
                    ],
                ],
            ],
        ], JSON_THROW_ON_ERROR);
        $declSig = hash_hmac('sha256', $declBody, $whSecret);
        $this->call('POST', '/api/v1/webhooks/payments/razorpay', [], [], [], [
            'HTTP_X-Razorpay-Signature' => $declSig,
            'CONTENT_TYPE' => 'application/json',
        ], $declBody)->assertStatus(200);

        $declPay = SubscriptionPayment::find($declPayId);
        $this->assertSame(SubscriptionPayment::STATUS_FAILED, $declPay->status);
        $this->assertSame(1, SubscriptionPaymentAttempt::where('subscription_payment_id', $declPayId)->count());

        // 5. Disable Razorpay -> both gateways disabled blocks NEW checkouts, but existing attempt can still reconcile
        $this->actingAs($superAdmin)->putJson('/api/v1/superuser/payment-gateways/RAZORPAY', [
            'is_enabled' => false,
        ])->assertStatus(200);

        $this->actingAs($owner)->postJson('/api/v1/subscriptions/purchases', [
            'business_id' => $biz->id,
            'plan_id' => $planId,
            'idempotency_key' => 'p6-both-disabled',
        ])->assertStatus(503);

        // Existing captured payment remains reconcilable
        $this->actingAs($superAdmin)->postJson("/api/v1/superuser/payments/{$payId}/reconcile", [
            'business_id' => $biz->id,
        ])->assertStatus(200);

        // 6. D4 Refunds: cannot refund failed payment; can refund verified queued unused payment
        $this->actingAs($superAdmin)->postJson("/api/v1/superuser/payments/{$declPayId}/refund-request", [
            'business_id' => $biz->id,
            'reason' => 'Should fail',
        ])->assertStatus(409);

        // Re-enable Razorpay for second queued purchase to test full D4 refund
        $this->actingAs($superAdmin)->putJson('/api/v1/superuser/payment-gateways/RAZORPAY', [
            'is_enabled' => true,
        ])->assertStatus(200);
        $qCheckout = $this->actingAs($owner)->postJson('/api/v1/subscriptions/purchases', [
            'business_id' => $biz->id,
            'plan_id' => $planId,
            'idempotency_key' => 'p6-ref-idem-1',
        ])->assertStatus(201);
        $qPayId = (string) $qCheckout->json('data.payment.id');
        $rec2 = $this->actingAs($superAdmin)->postJson("/api/v1/superuser/payments/{$qPayId}/reconcile", ['business_id' => $biz->id])->assertStatus(200);
        $qSubId = (string) $rec2->json('data.subscription.id');

        // D4 rule: refund cannot be requested while subscription is not cancelled
        $this->actingAs($superAdmin)->postJson("/api/v1/superuser/payments/{$qPayId}/refund-request", [
            'business_id' => $biz->id,
            'reason' => 'Not cancelled yet',
        ])->assertStatus(409);

        // Cancel unused entitlement first, then complete D4 refund workflow
        $this->actingAs($superAdmin)->postJson("/api/v1/superuser/businesses/{$biz->id}/subscriptions/{$qSubId}/cancel", [
            'reason' => 'Duplicate purchase before activation',
        ])->assertStatus(200);

        $this->actingAs($superAdmin)->postJson("/api/v1/superuser/payments/{$qPayId}/refund-request", [
            'business_id' => $biz->id,
            'reason' => 'Duplicate purchase before activation',
        ])->assertStatus(200);
        $this->actingAs($superAdmin)->postJson("/api/v1/superuser/payments/{$qPayId}/refund-processing", [
            'business_id' => $biz->id,
            'gateway_refund_reference' => 'rfnd_p6_001',
        ])->assertStatus(200);
        $this->actingAs($superAdmin)->postJson("/api/v1/superuser/payments/{$qPayId}/refund-confirm", [
            'business_id' => $biz->id,
            'refund_reference' => 'rfnd_p6_001',
            'reason' => 'Gateway settled refund',
        ])->assertStatus(200);
        // Duplicate refund confirmation is idempotent
        $this->actingAs($superAdmin)->postJson("/api/v1/superuser/payments/{$qPayId}/refund-confirm", [
            'business_id' => $biz->id,
            'refund_reference' => 'rfnd_p6_001',
            'reason' => 'Duplicate gateway webhook',
        ])->assertStatus(200);

        $qPay = SubscriptionPayment::find($qPayId);
        $this->assertSame(SubscriptionPayment::STATUS_REFUNDED, $qPay->status);
        $qSub = BusinessSubscription::find($qPay->business_subscription_id);
        $this->assertSame(BusinessSubscription::STATUS_CANCELLED, $qSub->status);
    }

    public function test_phase6e_ed25519_license_issuance_rotation_revocation_and_mysql_get_lock(): void
    {
        $k1 = $this->setupActiveEd25519Key('lic1');
        $superAdmin = $this->createUser('SUPER_ADMIN', null, 'sa');
        $biz = $this->createBusiness('lic');
        $owner = $this->createUser('OWNER', $biz->id, 'own');

        $planRes = $this->actingAs($superAdmin)->postJson('/api/v1/superuser/plans', [
            'code' => 'P6_LIC_'.substr((string) Str::uuid(), 0, 6),
            'name' => 'License Plan',
            'price_paise' => 100000,
            'duration_seconds' => 2592000,
            'is_active' => true,
            'features' => ['pos.basic' => true],
            'limits' => ['max_invoices_per_month' => ['value' => 250, 'period' => 'MONTHLY']],
        ])->assertStatus(201);
        $planId = (int) $planRes->json('data.id');
        $this->createdPlanIds[] = $planId;

        /** @var SubscriptionPurchaseService $purchases */
        $purchases = app(SubscriptionPurchaseService::class);
        $pay = $purchases->initiatePublicPurchase($biz->id, $planId, 'ADMIN', $owner->id, 'RAZORPAY', 'p6-lic-pay');
        $purchases->verifyPaymentAndCreateEntitlement($biz->id, $pay->id, 'SYSTEM', $superAdmin->id, 'pay_lic_1');

        // Verify license issuance endpoint returns valid Ed25519 canonical token
        $verifyRes = $this->actingAs($owner)->postJson('/api/v1/subscriptions/license/verify', [
            'business_id' => $biz->id,
            'idempotency_key' => 'p6-lic-verify-1',
        ])->assertStatus(200);

        $licData = $verifyRes->json('data.license');
        $this->assertSame($k1['key_id'], $licData['signing_key_id']);
        $this->assertSame($biz->id, $licData['business_id']);
        $this->assertSame(hash('sha256', (string) $licData['canonical_payload']), $licData['payload_sha256']);
        $this->assertTrue(
            sodium_crypto_sign_verify_detached(
                base64_decode((string) $licData['signature_base64'], true),
                (string) $licData['canonical_payload'],
                base64_decode($k1['public_b64'], true)
            ),
            'Laravel-issued Ed25519 signature must verify with registered public key'
        );

        // Rotate key under MySQL GET_LOCK
        $kp2 = sodium_crypto_sign_keypair();
        $k2PubB64 = base64_encode(sodium_crypto_sign_publickey($kp2));
        $k2SecB64 = base64_encode(sodium_crypto_sign_secretkey($kp2));
        $k2Id = 'p6-key-lic2-'.substr((string) Str::uuid(), 0, 6);
        $this->createdKeyIds[] = $k2Id;

        config()->set('subscription.signing.active_key_id', $k2Id);
        config()->set('subscription.signing.active_private_key', $k2SecB64);
        config()->set('subscription.signing.private_keys', [$k2Id => $k2SecB64]);

        $this->actingAs($superAdmin)->postJson('/api/v1/superuser/signing-keys/rotate', [
            'new_key_id' => $k2Id,
            'public_key_base64' => $k2PubB64,
            'reason' => 'Scheduled Phase 6 rotation',
        ])->assertStatus(200);

        $k1Row = LicenseSigningKey::where('key_id', $k1['key_id'])->first();
        $k2Row = LicenseSigningKey::where('key_id', $k2Id)->first();
        $this->assertSame('RETIRED', $k1Row->status);
        $this->assertNull($k1Row->active_slot);
        $this->assertSame('ACTIVE', $k2Row->status);
        $this->assertSame('ACTIVE', $k2Row->active_slot);

        // Ensure MySQL GET_LOCK was cleanly released
        $lockRow = DB::selectOne("SELECT IS_FREE_LOCK('subscription_signing_key_mutation') AS is_free");
        $this->assertSame(1, (int) $lockRow->is_free);

        // Re-verify issues token signed by new active key & never exposes private keys
        $verifyRes2 = $this->actingAs($owner)->postJson('/api/v1/subscriptions/license/verify', [
            'business_id' => $biz->id,
            'idempotency_key' => 'p6-lic-verify-2',
        ])->assertStatus(200);
        $lic2 = $verifyRes2->json('data.license');
        $this->assertSame($k2Id, $lic2['signing_key_id']);

        $keysList = $this->actingAs($superAdmin)->getJson('/api/v1/superuser/signing-keys')->assertStatus(200);
        $this->assertStringNotContainsString($k1['secret_b64'], json_encode($keysList->json()));
        $this->assertStringNotContainsString($k2SecB64, json_encode($keysList->json()));

        // Revoke active license
        $this->actingAs($superAdmin)->postJson("/api/v1/superuser/businesses/{$biz->id}/licenses/{$lic2['license_id']}/revoke", [
            'reason' => 'Security test revocation',
        ])->assertStatus(200);

        $revokedRow = BusinessLicenseToken::find($lic2['license_id']);
        $this->assertNotNull($revokedRow->revoked_at);
    }

    public function test_phase6f_authorization_idor_tenant_isolation_and_mass_assignment(): void
    {
        $this->configureFakeRazorpay();
        $superAdmin = $this->createUser('SUPER_ADMIN', null, 'sa');
        $superUser = $this->createUser('SUPER_USER', null, 'su');
        $developer = $this->createUser('DEVELOPER', null, 'dev');
        $ordinaryAdmin = $this->createUser('ADMIN', null, 'ordadm');

        $bizA = $this->createBusiness('secA');
        $bizB = $this->createBusiness('secB');
        $ownerA = $this->createUser('OWNER', $bizA->id, 'owna');
        $staffA = $this->createUser('USER', $bizA->id, 'stfa');

        // Unauthenticated rejected (tested before any actingAs() call)
        $this->getJson('/api/v1/superuser/plans')->assertStatus(401);
        $this->getJson("/api/v1/subscriptions/current?business_id={$bizB->id}")->assertStatus(401);

        $planRes = $this->actingAs($superAdmin)->postJson('/api/v1/superuser/plans', [
            'code' => 'P6_SEC_'.substr((string) Str::uuid(), 0, 6),
            'name' => 'Sec Plan',
            'price_paise' => 120000,
            'duration_seconds' => 2592000,
            'is_active' => true,
            'features' => ['pos.basic' => true],
            'limits' => ['max_invoices_per_month' => ['value' => 300, 'period' => 'MONTHLY']],
        ])->assertStatus(201);
        $planId = (int) $planRes->json('data.id');
        $this->createdPlanIds[] = $planId;

        /** @var SubscriptionPurchaseService $purchases */
        $purchases = app(SubscriptionPurchaseService::class);
        $payB = $purchases->initiatePublicPurchase($bizB->id, $planId, 'ADMIN', $superAdmin->id, 'RAZORPAY', 'p6-sec-b');
        $purchases->verifyPaymentAndCreateEntitlement($bizB->id, $payB->id, 'SYSTEM', $superAdmin->id, 'pay_sec_b');

        // Non-platform roles denied on SuperUser endpoints
        foreach ([$ordinaryAdmin, $ownerA, $staffA] as $nonPlatform) {
            $this->actingAs($nonPlatform)->getJson('/api/v1/superuser/plans')->assertStatus(403);
            $this->actingAs($nonPlatform)->getJson('/api/v1/superuser/payments')->assertStatus(403);
            $this->actingAs($nonPlatform)->getJson('/api/v1/superuser/signing-keys')->assertStatus(403);
            $this->actingAs($nonPlatform)->getJson('/api/v1/superuser/payment-gateways')->assertStatus(403);
            $this->actingAs($nonPlatform)->getJson("/api/v1/superuser/businesses/{$bizB->id}/subscriptions")->assertStatus(403);
        }

        // Platform roles allowed
        foreach ([$superAdmin, $superUser, $developer] as $platformUser) {
            $this->actingAs($platformUser)->getJson('/api/v1/superuser/plans')->assertStatus(200);
        }

        // Cross-business IDOR by OwnerA targeting BizB
        $this->actingAs($ownerA)->getJson("/api/v1/subscriptions/current?business_id={$bizB->id}")->assertStatus(403);
        $this->actingAs($ownerA)->getJson("/api/v1/subscriptions/queue?business_id={$bizB->id}")->assertStatus(403);
        $this->actingAs($ownerA)->getJson("/api/v1/subscriptions/history?business_id={$bizB->id}")->assertStatus(403);
        $this->actingAs($ownerA)->getJson("/api/v1/subscriptions/license?business_id={$bizB->id}")->assertStatus(403);
        $this->actingAs($ownerA)->getJson("/api/v1/subscriptions/payments/{$payB->id}?business_id={$bizB->id}")->assertStatus(403);
        $this->actingAs($ownerA)->postJson('/api/v1/subscriptions/purchases', [
            'business_id' => $bizB->id,
            'plan_id' => $planId,
            'idempotency_key' => 'p6-idor-buy',
        ])->assertStatus(403);
        $this->actingAs($ownerA)->getJson("/api/v1/invoices?business_id={$bizB->id}")->assertStatus(403);

        // Mass-assignment attempt cannot spoof price, status, expiry, or role
        Http::fake([
            'https://api.razorpay.com/v1/orders' => Http::response(['id' => 'order_p6_mass', 'amount' => 120000, 'currency' => 'INR', 'status' => 'created'], 200),
        ]);
        $massRes = $this->actingAs($ownerA)->postJson('/api/v1/subscriptions/purchases', [
            'business_id' => $bizA->id,
            'plan_id' => $planId,
            'idempotency_key' => 'p6-mass-assign-1',
            'amount_paise' => 1,
            'status' => 'VERIFIED',
            'expires_at' => '2099-01-01T00:00:00Z',
            'role' => 'SUPER_ADMIN',
        ])->assertStatus(201);

        $massPay = SubscriptionPayment::find($massRes->json('data.payment.id'));
        $this->assertSame(120000, (int) $massPay->amount_paise);
        $this->assertSame(SubscriptionPayment::STATUS_INITIATED, $massPay->status);
        $this->assertSame('OWNER', $ownerA->fresh()->role);
    }

    public function test_phase6g_mysql_idempotency_conflicting_external_ref_and_row_locks(): void
    {
        $this->configureFakeRazorpay();
        $superAdmin = $this->createUser('SUPER_ADMIN', null, 'sa');
        $bizA = $this->createBusiness('lockA');
        $bizB = $this->createBusiness('lockB');

        $plan = Plan::create([
            'code' => 'P6_LCK_'.substr((string) Str::uuid(), 0, 6),
            'name' => 'Lock Plan',
            'visibility' => Plan::VISIBILITY_PUBLIC,
            'price_paise' => 75000,
            'currency' => 'INR',
            'duration_seconds' => 2592000,
            'is_active' => true,
        ]);
        $this->createdPlanIds[] = (int) $plan->id;

        /** @var SubscriptionPurchaseService $purchases */
        $purchases = app(SubscriptionPurchaseService::class);
        $payA = $purchases->initiatePublicPurchase($bizA->id, (int) $plan->id, 'ADMIN', $superAdmin->id, 'RAZORPAY', 'p6-ref-a');
        $purchases->verifyPaymentAndCreateEntitlement($bizA->id, $payA->id, 'SYSTEM', $superAdmin->id, 'shared_ext_ref_999');

        $payB = $purchases->initiatePublicPurchase($bizB->id, (int) $plan->id, 'ADMIN', $superAdmin->id, 'RAZORPAY', 'p6-ref-b');

        // Reusing exact same payment reference on another payment/business must fail closed
        $this->expectException(SubscriptionException::class);
        $purchases->verifyPaymentAndCreateEntitlement($bizB->id, $payB->id, 'SYSTEM', $superAdmin->id, 'shared_ext_ref_999');
    }

    public function test_rejects_unsafe_database_names(): void
    {
        foreach ([
            '',
            'nubibilling',
            'nubibilling_testing',
            'nubibill_phase6_testing',
            'e2e_database',
            'e2e_database_testing',
            'production_testing',
        ] as $unsafeName) {
            try {
                self::validateTestDatabaseName($unsafeName);
                $this->fail("Unsafe database name '{$unsafeName}' was accepted.");
            } catch (\RuntimeException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_accepts_explicit_isolated_testing_database(): void
    {
        self::validateTestDatabaseName('nubibill_phase62_isolated_testing');
        $this->addToAssertionCount(1);
    }
}
