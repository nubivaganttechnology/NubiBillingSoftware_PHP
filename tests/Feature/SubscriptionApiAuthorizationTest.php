<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\BusinessLicenseToken;
use App\Models\BusinessSubscription;
use App\Models\LicenseSigningKey;
use App\Models\Plan;
use App\Models\PlanFeature;
use App\Models\PlanLimit;
use App\Models\SubscriptionPayment;
use App\Models\User;
use App\Services\Subscription\Ed25519KeyManager;
use App\Services\Subscription\LicensePayloadCanonicalizer;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class SubscriptionApiAuthorizationTest extends TestCase
{
    private string $keyId = 'key-phase3-2026-12';

    private string $publicKeyBase64 = '';

    private string $privateKeyBase64 = '';

    protected function setUp(): void
    {
        parent::setUp();

        $this->createMinimalUserAndBusinessTables();

        (require database_path('migrations/2026_12_10_000001_create_subscription_plans_tables.php'))->up();
        (require database_path('migrations/2026_12_10_000002_create_business_subscriptions_and_snapshots_tables.php'))->up();
        (require database_path('migrations/2026_12_10_000003_create_subscription_overrides_payments_audit_and_licenses_tables.php'))->up();
        (require database_path('migrations/2026_12_10_000004_add_signing_active_slot_and_license_idempotency.php'))->up();
        (require database_path('migrations/2026_12_10_000005_create_subscription_gateway_tables.php'))->up();
        (require database_path('migrations/2026_12_10_000006_add_lifecycle_state_to_business_license_tokens.php'))->up();

        $kp = sodium_crypto_sign_keypair();
        $this->privateKeyBase64 = base64_encode(sodium_crypto_sign_secretkey($kp));
        $this->publicKeyBase64 = base64_encode(sodium_crypto_sign_publickey($kp));

        config([
            'subscription.signing.active_key_id' => $this->keyId,
            'subscription.signing.active_private_key' => $this->privateKeyBase64,
            'subscription.signing.private_keys' => json_encode([$this->keyId => $this->privateKeyBase64]),
            'subscription.gateways.paytm.merchant_id' => 'MID_TEST',
            'subscription.gateways.paytm.merchant_key' => 'MKEY_TEST',
            'subscription.gateways.paytm.webhook_secret' => 'PTM_WH_SECRET',
            'subscription.gateways.razorpay.key_id' => 'rzp_test_1',
            'subscription.gateways.razorpay.key_secret' => 'rzp_secret_1',
            'subscription.gateways.razorpay.webhook_secret' => 'RZP_WH_SECRET',
        ]);

        app(Ed25519KeyManager::class)->registerPublicKey($this->keyId, $this->publicKeyBase64, true, null, 'TEST_SETUP', 'Setup');
    }

    private function createMinimalUserAndBusinessTables(): void
    {
        Schema::create('users', function (Blueprint $table): void {
            $table->string('id', 100)->primary();
            $table->string('name')->nullable();
            $table->string('email')->unique();
            $table->string('password')->nullable();
            $table->string('role', 32)->default('OWNER');
            $table->string('status', 32)->default('ACTIVE');
            $table->boolean('is_active')->default(true);
            $table->json('payload')->nullable();
            $table->softDeletes();
            $table->timestamps();
        });

        Schema::create('businesses', function (Blueprint $table): void {
            $table->string('id', 100)->primary();
            $table->string('owner_uid', 100)->nullable()->index();
            $table->string('name')->nullable();
            $table->string('status', 32)->default('ACTIVE');
            $table->tinyInteger('is_deleted')->default(0);
            $table->json('payload')->nullable();
            $table->timestamps();
        });

        Schema::create('employees', function (Blueprint $table): void {
            $table->string('id', 100)->primary();
            $table->string('business_id', 100)->nullable();
            $table->string('status', 32)->default('active');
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

        Schema::create('app_remote_feature_flags', function (Blueprint $table): void {
            $table->id();
            $table->string('feature_key')->unique();
            $table->string('feature_name');
            $table->text('description')->nullable();
            $table->string('category')->default('MODULE');
            $table->boolean('is_enabled')->default(true);
            $table->string('target_business_id')->nullable();
            $table->string('target_platform')->nullable();
            $table->string('min_app_version')->nullable();
            $table->string('disabled_reason')->nullable();
            $table->string('updated_by')->nullable();
            $table->timestamps();
        });
    }

    private function createUser(string $id, string $role = 'OWNER'): User
    {
        $user = new User;
        $user->forceFill([
            'id' => $id,
            'name' => $id,
            'email' => "{$id}@example.com",
            'password' => bcrypt('Secret#123'),
            'role' => $role,
            'status' => 'ACTIVE',
            'is_active' => true,
        ]);
        $user->save();

        return $user;
    }

    private function createBusiness(string $id, string $ownerUid): Business
    {
        $biz = new Business;
        $biz->forceFill([
            'id' => $id,
            'owner_uid' => $ownerUid,
            'name' => "Business {$id}",
            'status' => 'ACTIVE',
            'is_deleted' => 0,
            'payload' => ['businessId' => $id, 'ownerUid' => $ownerUid],
        ]);
        $biz->save();

        return $biz;
    }

    private function createPlan(string $code, string $visibility = Plan::VISIBILITY_PUBLIC, ?string $targetBusinessId = null, bool $isActive = true): Plan
    {
        $plan = Plan::create([
            'code' => $code,
            'name' => strtoupper($code),
            'visibility' => $visibility,
            'target_business_id' => $targetBusinessId,
            'price_paise' => 99900,
            'currency' => 'INR',
            'duration_seconds' => 2592000,
            'plan_version' => 1,
            'is_active' => $isActive,
        ]);
        PlanFeature::create(['plan_id' => $plan->id, 'feature_key' => 'pos.basic', 'is_enabled' => true]);
        PlanLimit::create(['plan_id' => $plan->id, 'limit_key' => 'max_outlets', 'limit_value' => 2, 'limit_period' => 'LIFETIME']);

        return $plan;
    }

    public function test_unauthenticated_requests_and_cross_business_access_are_blocked(): void
    {
        $this->getJson('/api/v1/subscriptions/plans')->assertStatus(401);
        $this->getJson('/api/v1/subscriptions/current?business_id=BIZ-1')->assertStatus(401);
        $this->getJson('/api/v1/superuser/plans')->assertStatus(401);

        $owner1 = $this->createUser('OWNER-1');
        $owner2 = $this->createUser('OWNER-2');
        $this->createBusiness('BIZ-1', 'OWNER-1');
        $this->createBusiness('BIZ-2', 'OWNER-2');

        Sanctum::actingAs($owner1);

        // Tampered cross-business access attempts fail with 403
        $this->getJson('/api/v1/subscriptions/current?business_id=BIZ-2')->assertStatus(403);
        $this->getJson('/api/v1/subscriptions/queue?business_id=BIZ-2')->assertStatus(403);
        $this->postJson('/api/v1/subscriptions/purchases', [
            'business_id' => 'BIZ-2',
            'plan_id' => 1,
        ])->assertStatus(403);

        // Customer cannot access SuperUser admin APIs
        $this->getJson('/api/v1/superuser/plans')->assertStatus(403);
        $this->getJson('/api/v1/superuser/signing-keys')->assertStatus(403);
        $this->putJson('/api/v1/superuser/payment-gateways/PAYTM', ['is_enabled' => false])->assertStatus(403);

        // Non-privileged staff cannot initiate purchases or switch plans
        $staff = $this->createUser('STAFF-1', 'STAFF');
        DB::table('employees')->insert([
            'id' => 'EMP-1',
            'business_id' => 'BIZ-1',
            'status' => 'active',
            'is_deleted' => 0,
            'payload' => json_encode(['fields' => [
                'uid' => 'STAFF-1',
                'ownerUid' => 'OWNER-1',
                'businessIds' => ['BIZ-1'],
                'permissionIds' => ['sales.create'],
            ]]),
        ]);
        $publicPlan = $this->createPlan('PRO_MONTHLY');
        Sanctum::actingAs($staff);

        $this->getJson('/api/v1/subscriptions/current?business_id=BIZ-1')->assertStatus(200);
        $this->postJson('/api/v1/subscriptions/purchases', [
            'business_id' => 'BIZ-1',
            'plan_id' => $publicPlan->id,
        ])->assertStatus(403);
    }

    public function test_customer_cannot_see_or_purchase_private_plans_or_switch_without_confirmation(): void
    {
        $owner = $this->createUser('OWNER-A');
        $this->createBusiness('BIZ-A', 'OWNER-A');
        $publicPlan = $this->createPlan('BASIC_M');
        $inactivePlan = $this->createPlan('OLD_M', Plan::VISIBILITY_PUBLIC, null, false);
        $privatePlan = $this->createPlan('VIP_ENT', Plan::VISIBILITY_PRIVATE, 'BIZ-A', true);

        Sanctum::actingAs($owner);

        $listRes = $this->getJson('/api/v1/subscriptions/plans')->assertStatus(200);
        $codes = collect($listRes->json('data.plans'))->pluck('code')->all();
        $this->assertSame(['BASIC_M'], $codes);

        $this->getJson('/api/v1/subscriptions/plans/'.$privatePlan->id)->assertStatus(404);
        $this->getJson('/api/v1/subscriptions/plans/'.$inactivePlan->id)->assertStatus(404);

        // Private self-service purchase rejected
        $this->postJson('/api/v1/subscriptions/purchases', [
            'business_id' => 'BIZ-A',
            'plan_id' => $privatePlan->id,
        ])->assertStatus(403)->assertJsonPath('code', 'PRIVATE_PLAN_SELF_SERVICE_PROHIBITED');

        // Offline purchase & offline switch rejected
        $this->postJson('/api/v1/subscriptions/purchases', [
            'business_id' => 'BIZ-A',
            'plan_id' => $publicPlan->id,
            'offline' => true,
        ])->assertStatus(403)->assertJsonPath('code', 'OFFLINE_PURCHASE_PROHIBITED');

        // Switch without confirm=true rejected
        $this->postJson('/api/v1/subscriptions/switch-now', [
            'business_id' => 'BIZ-A',
            'target_subscription_id' => (string) Str::uuid(),
            'confirm' => false,
        ])->assertStatus(422)->assertJsonPath('code', 'SWITCH_CONFIRMATION_REQUIRED');
    }

    public function test_superuser_plan_private_override_suspend_restore_keys_and_customer_switch_flow(): void
    {
        $admin = $this->createUser('ADMIN-1', 'SUPER_ADMIN');
        $owner = $this->createUser('OWNER-X');
        $this->createBusiness('BIZ-X', 'OWNER-X');

        Http::fake([
            'https://api.razorpay.com/v1/orders' => Http::sequence()
                ->push(['id' => 'order_RZP_1', 'status' => 'created'], 200)
                ->push(['id' => 'order_RZP_2', 'status' => 'created'], 200),
        ]);

        // 1. SuperUser creates two public plans
        Sanctum::actingAs($admin);
        $plan1Res = $this->postJson('/api/v1/superuser/plans', [
            'code' => 'STARTER_M',
            'name' => 'Starter Monthly',
            'price_paise' => 49900,
            'duration_seconds' => 2592000,
            'features' => ['pos.basic' => true, 'pos.barcode' => false],
            'limits' => ['max_outlets' => ['value' => 1, 'period' => 'LIFETIME']],
        ])->assertStatus(201);
        $starterId = $plan1Res->json('data.id');

        $plan2Res = $this->postJson('/api/v1/superuser/plans', [
            'code' => 'PRO_M',
            'name' => 'Pro Monthly',
            'price_paise' => 149900,
            'duration_seconds' => 2592000,
            'features' => ['pos.basic' => true, 'pos.barcode' => true],
            'limits' => ['max_outlets' => ['value' => 5, 'period' => 'LIFETIME']],
        ])->assertStatus(201);
        $proId = $plan2Res->json('data.id');

        // 2. Customer buys STARTER_M and PRO_M; Razorpay webhooks verify both
        Sanctum::actingAs($owner);
        $buy1 = $this->postJson('/api/v1/subscriptions/purchases', [
            'business_id' => 'BIZ-X',
            'plan_id' => $starterId,
            'idempotency_key' => 'buy-starter-1',
        ])->assertStatus(201);
        $order1 = $buy1->json('data.checkout.order_id');
        $payment1Id = $buy1->json('data.payment.id');

        $buy2 = $this->postJson('/api/v1/subscriptions/purchases', [
            'business_id' => 'BIZ-X',
            'plan_id' => $proId,
            'idempotency_key' => 'buy-pro-2',
        ])->assertStatus(201);
        $order2 = $buy2->json('data.checkout.order_id');

        $this->sendSignedRazorpayWebhook($order1, 'pay_RZP_1', $payment1Id, 49900)->assertStatus(200);
        $this->sendSignedRazorpayWebhook($order2, 'pay_RZP_2', $buy2->json('data.payment.id'), 149900)->assertStatus(200);

        // Editing PRO_M template does not alter BIZ-X's already purchased snapshot
        Sanctum::actingAs($admin);
        $this->putJson("/api/v1/superuser/plans/{$proId}", [
            'price_paise' => 299900,
            'features' => ['pos.basic' => true, 'pos.barcode' => false],
        ])->assertStatus(200)->assertJsonPath('data.plan_version', 2);

        // Issue a license for active STARTER_M and verify every signed field & public key
        Sanctum::actingAs($owner);
        $licRes = $this->postJson('/api/v1/subscriptions/license/verify', [
            'business_id' => 'BIZ-X',
            'idempotency_key' => 'lic-starter-1',
        ])->assertStatus(200);
        $starterLicenseId = $licRes->json('data.license.license_id');
        $canonicalPayload = $licRes->json('data.license.canonical_payload');
        $signatureBase64 = $licRes->json('data.license.signature_base64');
        $returnedPubKey = $licRes->json('data.verification_public_key.public_key_base64');

        $this->assertNotEmpty($canonicalPayload);
        $this->assertNotEmpty($signatureBase64);
        $this->assertSame($this->keyId, $licRes->json('data.license.signing_key_id'));
        $this->assertSame($this->keyId, $licRes->json('data.verification_public_key.key_id'));
        $this->assertSame($this->publicKeyBase64, $returnedPubKey);
        $this->assertSame(259200, $licRes->json('data.license.offline_verification_ttl_seconds'));
        $this->assertNotEmpty($licRes->json('data.license.expires_at'));
        $this->assertNotEmpty($licRes->json('data.license.offline_valid_until'));

        $decoded = app(LicensePayloadCanonicalizer::class)->decodeAndValidate((string) $canonicalPayload);
        $this->assertSame('BIZ-X', $decoded['business_id']);
        $this->assertTrue(sodium_crypto_sign_verify_detached(
            base64_decode((string) $signatureBase64, true),
            (string) $canonicalPayload,
            base64_decode((string) $returnedPubKey, true),
        ));

        // GET /subscriptions/license must return accurate non-null license metadata & matching public key
        $this->getJson('/api/v1/subscriptions/license?business_id=BIZ-X')
            ->assertStatus(200)
            ->assertJsonPath('data.license.signing_key_id', $this->keyId)
            ->assertJsonPath('data.license.offline_verification_ttl_seconds', 259200)
            ->assertJsonPath('data.verification_public_key.key_id', $this->keyId);

        // Switch Now to queued PRO_M -> terminates STARTER_M & revokes starter license, keeps snapshot features!
        $queueRes = $this->getJson('/api/v1/subscriptions/queue?business_id=BIZ-X')->assertStatus(200);
        $proSubId = collect($queueRes->json('data.queue'))->firstWhere('plan_code', 'PRO_M')['id'];

        $switchRes = $this->postJson('/api/v1/subscriptions/switch-now', [
            'business_id' => 'BIZ-X',
            'target_subscription_id' => $proSubId,
            'confirm' => true,
            'reason' => 'Need barcode now',
        ])->assertStatus(200);

        $this->assertTrue((bool) $switchRes->json('data.resolved_entitlements.features')['pos.barcode']);
        $this->assertNotNull(BusinessLicenseToken::find($starterLicenseId)?->revoked_at);

        // Revoked starter license must fail verification
        $this->postJson('/api/v1/subscriptions/license/verify', [
            'business_id' => 'BIZ-X',
            'canonical_payload' => $canonicalPayload,
            'signature_base64' => $signatureBase64,
        ])->assertStatus(403)->assertJsonPath('code', 'LICENSE_REVOKED');

        // 3. SuperUser renews license, suspends, verifies license invalidation, and restores
        Sanctum::actingAs($admin);
        $issued2 = $this->postJson('/api/v1/superuser/businesses/BIZ-X/licenses/issue')->assertStatus(201);
        $proLicenseId = $issued2->json('data.license.license_id');
        $this->assertNotEmpty($issued2->json('data.license.canonical_payload'));
        $this->assertSame($this->keyId, $issued2->json('data.license.signing_key_id'));

        $this->getJson('/api/v1/superuser/businesses/BIZ-X/licenses')
            ->assertStatus(200)
            ->assertJsonPath('data.licenses.0.signing_key_id', $this->keyId)
            ->assertJsonPath('data.licenses.0.offline_verification_ttl_seconds', 259200);

        $this->postJson('/api/v1/superuser/businesses/BIZ-X/subscriptions/suspend', [
            'reason' => 'Compliance hold',
        ])->assertStatus(200)->assertJsonPath('data.subscription.status', BusinessSubscription::STATUS_SUSPENDED);

        $this->assertNotNull(BusinessLicenseToken::find($proLicenseId)?->revoked_at);

        Sanctum::actingAs($owner);
        $this->getJson('/api/v1/subscriptions/current?business_id=BIZ-X')
            ->assertStatus(200)
            ->assertJsonPath('data.status', BusinessSubscription::STATUS_SUSPENDED)
            ->assertJsonPath('data.has_active_subscription', false);

        Sanctum::actingAs($admin);
        $this->postJson('/api/v1/superuser/businesses/BIZ-X/subscriptions/restore', [
            'reason' => 'Cleared hold',
        ])->assertStatus(200)->assertJsonPath('data.entitlements.status', 'ACTIVE');

        // 4. Overrides + Signing keys inspection never returns private keys
        $this->putJson('/api/v1/superuser/businesses/BIZ-X/feature-overrides', [
            'overrides' => [[
                'feature_key' => 'reports.gst_tax',
                'is_enabled' => true,
                'reason' => 'Promo grant',
            ]],
        ])->assertStatus(200);

        $keysJson = $this->getJson('/api/v1/superuser/signing-keys')->assertStatus(200)->getContent();
        $this->assertStringNotContainsString($this->privateKeyBase64, $keysJson);

        // 5. Private plan creation, assignment, cancellation & D4 refund flow
        $privRes = $this->postJson('/api/v1/superuser/plans/private', [
            'target_business_id' => 'BIZ-X',
            'code' => 'CUSTOM_BIZ_X',
            'name' => 'Custom BIZ X',
            'price_paise' => 500000,
            'duration_seconds' => 2592000,
            'features' => ['pos.basic' => true],
            'limits' => ['max_outlets' => ['value' => 10, 'period' => 'LIFETIME']],
            'assign_immediately' => true,
        ])->assertStatus(201);
        $privSubId = $privRes->json('data.assigned_subscription.id');

        $verifyPriv = $this->postJson("/api/v1/superuser/businesses/BIZ-X/subscriptions/{$privSubId}/verify-private-payment", [
            'payment_reference' => 'NEFT_998877',
            'reason' => 'Bank statement verified',
        ])->assertStatus(200);
        $privPaymentId = $verifyPriv->json('data.payment.id');
        // Deferred because PRO_M public is active (D1)
        $this->assertSame(BusinessSubscription::STATUS_SCHEDULED, $verifyPriv->json('data.subscription.status'));

        // Admin cancels scheduled private sub -> payment must NOT auto-mark REFUNDED (D4)
        $this->postJson("/api/v1/superuser/businesses/BIZ-X/subscriptions/{$privSubId}/cancel", [
            'reason' => 'Customer withdrew custom request',
        ])->assertStatus(200);
        $this->assertSame(SubscriptionPayment::STATUS_VERIFIED, SubscriptionPayment::find($privPaymentId)?->status);

        // Separate D4 refund lifecycle
        $this->postJson("/api/v1/superuser/payments/{$privPaymentId}/refund-request", [
            'reason' => 'Approved manual refund',
        ])->assertStatus(200)->assertJsonPath('data.payment.status', SubscriptionPayment::STATUS_REFUND_REQUESTED);

        $this->postJson("/api/v1/superuser/payments/{$privPaymentId}/refund-processing", [
            'gateway_refund_reference' => 'BANK_REF_INIT',
        ])->assertStatus(200)->assertJsonPath('data.payment.status', SubscriptionPayment::STATUS_REFUND_PROCESSING);

        $this->postJson("/api/v1/superuser/payments/{$privPaymentId}/refund-confirm", [
            'refund_reference' => 'UTR_REFUND_77',
        ])->assertStatus(200)->assertJsonPath('data.payment.status', SubscriptionPayment::STATUS_REFUNDED);

        $this->assertNotEmpty($payment1Id);
        $this->assertSame(LicenseSigningKey::STATUS_ACTIVE, LicenseSigningKey::where('key_id', $this->keyId)->value('status'));
    }

    public function test_ordinary_admin_is_blocked_from_platform_superuser_subscription_routes_while_retaining_admin_routes(): void
    {
        $ordinaryAdmin = $this->createUser('ORD-ADMIN', 'ADMIN');
        $owner = $this->createUser('OWNER-PERM');
        $this->createBusiness('BIZ-PERM', 'OWNER-PERM');
        $publicPlan = $this->createPlan('PERM_PUB');

        Sanctum::actingAs($ordinaryAdmin);

        // Ordinary ADMIN must receive 403 on all sensitive platform SuperUser subscription endpoints
        $this->getJson('/api/v1/superuser/signing-keys')->assertStatus(403);
        $this->postJson('/api/v1/superuser/signing-keys/register', [
            'key_id' => 'unauthorized-key',
            'public_key_base64' => $this->publicKeyBase64,
        ])->assertStatus(403);
        $this->postJson('/api/v1/superuser/signing-keys/rotate', [
            'new_key_id' => 'unauthorized-rot',
            'public_key_base64' => $this->publicKeyBase64,
        ])->assertStatus(403);
        $this->postJson("/api/v1/superuser/signing-keys/{$this->keyId}/revoke", ['reason' => 'x'])->assertStatus(403);

        $this->getJson('/api/v1/superuser/payment-gateways')->assertStatus(403);
        $this->putJson('/api/v1/superuser/payment-gateways/RAZORPAY', ['is_enabled' => false])->assertStatus(403);

        $this->postJson('/api/v1/superuser/plans', [
            'code' => 'ORD_ADM',
            'name' => 'No',
            'price_paise' => 100,
            'duration_seconds' => 600,
            'features' => ['pos.basic' => true],
            'limits' => ['max_outlets' => ['value' => 1, 'period' => 'LIFETIME']],
        ])->assertStatus(403);
        $this->postJson('/api/v1/superuser/plans/private', [
            'target_business_id' => 'BIZ-PERM',
            'code' => 'ORD_PRIV',
            'name' => 'No',
            'price_paise' => 100,
            'duration_seconds' => 600,
            'features' => ['pos.basic' => true],
            'limits' => ['max_outlets' => ['value' => 1, 'period' => 'LIFETIME']],
        ])->assertStatus(403);

        $this->postJson('/api/v1/superuser/businesses/BIZ-PERM/subscriptions/suspend', ['reason' => 'test'])->assertStatus(403);
        $this->postJson('/api/v1/superuser/businesses/BIZ-PERM/subscriptions/restore', ['reason' => 'test'])->assertStatus(403);
        $this->putJson('/api/v1/superuser/businesses/BIZ-PERM/feature-overrides', [
            'overrides' => [['feature_key' => 'pos.basic', 'is_enabled' => true, 'reason' => 'test']],
        ])->assertStatus(403);
        $this->postJson('/api/v1/superuser/businesses/BIZ-PERM/licenses/issue')->assertStatus(403);
        $this->postJson('/api/v1/superuser/payments/nonexistent/verify-manual', ['payment_reference' => 'x'])->assertStatus(403);
        $this->postJson('/api/v1/superuser/payments/nonexistent/refund-confirm', ['refund_reference' => 'x'])->assertStatus(403);

        // Ordinary ADMIN still retains access to existing non-subscription /api/v1/admin/* endpoints
        $this->patchJson('/api/v1/admin/users/NONEXISTENT/status', ['status' => 'ACTIVE'])->assertStatus(404);
        $this->assertNotEmpty($publicPlan->id);
        $this->assertNotEmpty($owner->id);
    }

    public function test_ordinary_admin_is_blocked_from_global_feature_flags_and_kill_switch_while_platform_superuser_retains_access(): void
    {
        $ordinaryAdmin = $this->createUser('ORD-FLAG-ADMIN', 'ADMIN');
        $owner = $this->createUser('OWNER-FLAG', 'OWNER');
        $superUser = $this->createUser('SU-FLAG', 'SUPER_USER');
        $superAdmin = $this->createUser('SA-FLAG', 'SUPER_ADMIN');
        $developer = $this->createUser('DEV-FLAG', 'DEVELOPER');

        DB::table('app_remote_feature_flags')->insert([
            'feature_key' => 'pos.basic',
            'feature_name' => 'POS Basic',
            'description' => 'Core billing access',
            'category' => 'MODULE',
            'is_enabled' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // Unauthenticated requests are rejected
        $this->postJson('/api/v1/superuser/feature-flags/toggle', [
            'feature_key' => 'pos.basic',
            'is_enabled' => false,
        ])->assertStatus(401);

        // Non-platform roles (OWNER and ordinary ADMIN) must be rejected server-side with 403 FORBIDDEN
        foreach ([$owner, $ordinaryAdmin] as $unauthorizedActor) {
            Sanctum::actingAs($unauthorizedActor);

            $this->getJson('/api/v1/superuser/feature-flags')->assertStatus(403)->assertJsonPath('code', 'FORBIDDEN');
            $this->postJson('/api/v1/superuser/feature-flags/toggle', [
                'feature_key' => 'pos.basic',
                'is_enabled' => false,
                'disabled_reason' => 'Unauthorized kill attempt',
            ])->assertStatus(403)->assertJsonPath('code', 'FORBIDDEN');
            $this->postJson('/api/v1/superuser/feature-flags', [
                'feature_key' => 'pos.basic',
                'feature_name' => 'Tampered',
                'is_enabled' => false,
            ])->assertStatus(403)->assertJsonPath('code', 'FORBIDDEN');

            $this->getJson('/api/v1/superuser/user-overrides')->assertStatus(403)->assertJsonPath('code', 'FORBIDDEN');
            $this->postJson('/api/v1/superuser/user-overrides/toggle', [
                'user_id' => $owner->id,
                'feature_key' => 'pos.basic',
                'is_enabled' => false,
            ])->assertStatus(403)->assertJsonPath('code', 'FORBIDDEN');
            $this->deleteJson('/api/v1/superuser/user-overrides', [
                'user_id' => $owner->id,
                'feature_key' => 'pos.basic',
            ])->assertStatus(403)->assertJsonPath('code', 'FORBIDDEN');
        }

        // Flag state must remain untouched
        $this->assertTrue((bool) DB::table('app_remote_feature_flags')->where('feature_key', 'pos.basic')->value('is_enabled'));

        // Legitimate platform SuperUser roles (SUPER_USER, SUPER_ADMIN, DEVELOPER) retain full access
        foreach ([$superUser, $superAdmin, $developer] as $platformActor) {
            Sanctum::actingAs($platformActor);

            $this->getJson('/api/v1/superuser/feature-flags')->assertStatus(200);
            $this->postJson('/api/v1/superuser/feature-flags/toggle', [
                'feature_key' => 'pos.basic',
                'is_enabled' => false,
                'disabled_reason' => 'Authorized platform kill-switch check',
            ])->assertStatus(200)->assertJsonPath('data.is_enabled', false);

            $this->assertFalse((bool) DB::table('app_remote_feature_flags')->where('feature_key', 'pos.basic')->value('is_enabled'));

            $this->postJson('/api/v1/superuser/feature-flags', [
                'feature_key' => 'pos.basic',
                'feature_name' => 'POS Basic',
                'is_enabled' => true,
            ])->assertStatus(200);

            $this->assertTrue((bool) DB::table('app_remote_feature_flags')->where('feature_key', 'pos.basic')->value('is_enabled'));

            $this->postJson('/api/v1/superuser/user-overrides/toggle', [
                'user_id' => $owner->id,
                'feature_key' => 'pos.basic',
                'is_enabled' => true,
            ])->assertStatus(200);
            $this->getJson('/api/v1/superuser/user-overrides')->assertStatus(200);
            $this->deleteJson('/api/v1/superuser/user-overrides', [
                'user_id' => $owner->id,
                'feature_key' => 'pos.basic',
            ])->assertStatus(200);
        }
    }

    public function test_superuser_returns_404_for_missing_business_and_blocks_arbitrary_manual_public_verification(): void
    {
        $superUser = $this->createUser('SU-CHECK', 'SUPER_USER');
        $owner = $this->createUser('OWNER-MAN');
        $this->createBusiness('BIZ-MAN', 'OWNER-MAN');
        $plan = $this->createPlan('MAN_PUB');

        Sanctum::actingAs($superUser);
        $this->getJson('/api/v1/superuser/businesses/DOES-NOT-EXIST/subscriptions')->assertStatus(404);
        $this->getJson('/api/v1/superuser/businesses/DOES-NOT-EXIST/subscription-audits')->assertStatus(404);
        $this->getJson('/api/v1/superuser/businesses/DOES-NOT-EXIST/licenses')->assertStatus(404);

        Http::fake([
            'https://api.razorpay.com/v1/orders' => Http::response(['id' => 'order_RZP_MAN', 'status' => 'created'], 200),
        ]);
        Sanctum::actingAs($owner);
        $buy = $this->postJson('/api/v1/subscriptions/purchases', [
            'business_id' => 'BIZ-MAN',
            'plan_id' => $plan->id,
            'idempotency_key' => 'idem-man-check',
        ])->assertStatus(201);
        $paymentId = $buy->json('data.payment.id');

        Sanctum::actingAs($superUser);
        // Arbitrary manual verification without explicit override + reason must fail
        $this->postJson("/api/v1/superuser/payments/{$paymentId}/verify-manual", [
            'payment_reference' => 'ARBITRARY_REF',
        ])->assertStatus(422)->assertJsonPath('code', 'MANUAL_OVERRIDE_CONFIRMATION_REQUIRED');

        // Explicit audited override with reason succeeds
        $this->postJson("/api/v1/superuser/payments/{$paymentId}/verify-manual", [
            'payment_reference' => 'VERIFIED_BANK_UTR_123',
            'manual_override' => true,
            'reason' => 'Confirmed settlement in Razorpay merchant dashboard',
        ])->assertStatus(200);
    }

    private function sendSignedRazorpayWebhook(string $orderId, string $txnId, string $paymentId, int $amountPaise): TestResponse
    {
        $payload = json_encode([
            'event' => 'payment.captured',
            'payload' => [
                'payment' => [
                    'entity' => [
                        'id' => $txnId,
                        'order_id' => $orderId,
                        'amount' => $amountPaise,
                        'currency' => 'INR',
                        'status' => 'captured',
                        'notes' => ['subscription_payment_id' => $paymentId],
                    ],
                ],
            ],
        ], JSON_THROW_ON_ERROR);

        $sig = hash_hmac('sha256', $payload, 'RZP_WH_SECRET');

        return $this->call('POST', '/api/v1/webhooks/payments/razorpay', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_RAZORPAY_SIGNATURE' => $sig,
        ], $payload);
    }
}
