<?php

namespace Tests\Feature;

use App\Exceptions\SubscriptionException;
use App\Models\Business;
use App\Models\BusinessLicenseToken;
use App\Models\BusinessSubscription;
use App\Models\Plan;
use App\Models\PlanFeature;
use App\Models\PlanLimit;
use App\Models\SubscriptionAuditLog;
use App\Models\SubscriptionPayment;
use App\Models\User;
use App\Services\Subscription\Ed25519KeyManager;
use App\Services\Subscription\LicensePayloadCanonicalizer;
use App\Services\Subscription\SubscriptionEntitlementService;
use App\Services\Subscription\SubscriptionLicenseService;
use App\Services\Subscription\SubscriptionLicenseVerifier;
use App\Services\Subscription\SubscriptionLifecycleService;
use App\Services\Subscription\SubscriptionPurchaseService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class EnterprisePerpetualLicenseTest extends TestCase
{
    private User $superAdmin;

    private User $ordinaryAdmin;

    private User $ownerA;

    private User $ownerB;

    private Business $bizA;

    private Business $bizB;

    private string $keyId = 'ent-perp-key-1';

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

        (require database_path('migrations/2026_12_10_000001_create_subscription_plans_tables.php'))->up();
        (require database_path('migrations/2026_12_10_000002_create_business_subscriptions_and_snapshots_tables.php'))->up();
        (require database_path('migrations/2026_12_10_000003_create_subscription_overrides_payments_audit_and_licenses_tables.php'))->up();
        (require database_path('migrations/2026_12_10_000004_add_signing_active_slot_and_license_idempotency.php'))->up();
        (require database_path('migrations/2026_12_10_000005_create_subscription_gateway_tables.php'))->up();
        (require database_path('migrations/2026_12_10_000006_add_lifecycle_state_to_business_license_tokens.php'))->up();
        (require database_path('migrations/2026_12_10_000009_add_reference_slots_to_subscription_payments.php'))->up();
        (require database_path('migrations/2026_12_10_000010_add_perpetual_entitlement_mode_to_plans_and_subscriptions.php'))->up();

        Schema::create('app_remote_feature_flags', function (Blueprint $table): void {
            $table->id();
            $table->string('feature_key')->unique();
            $table->string('feature_name');
            $table->string('category')->default('MODULE');
            $table->boolean('is_enabled')->default(true);
            $table->string('target_business_id')->nullable();
            $table->string('target_platform')->nullable();
            $table->string('min_app_version')->nullable();
            $table->string('description')->nullable();
            $table->string('updated_by')->nullable();
            $table->timestamps();
        });

        Schema::create('audit_logs', function (Blueprint $table): void {
            $table->string('id', 100)->primary();
            $table->string('document_path', 500)->nullable();
            $table->string('super_admin_id', 255)->nullable();
            $table->string('module', 100)->nullable();
            $table->string('record_id', 255)->nullable();
            $table->string('action', 50)->nullable();
            $table->json('previous_values')->nullable();
            $table->json('updated_values')->nullable();
            $table->string('status', 50)->default('ACTIVE');
            $table->boolean('is_deleted')->default(false);
            $table->json('payload')->nullable();
            $table->timestamps();
        });

        $kp = sodium_crypto_sign_keypair();
        $privB64 = base64_encode(sodium_crypto_sign_secretkey($kp));
        $pubB64 = base64_encode(sodium_crypto_sign_publickey($kp));

        config([
            'subscription.offline_verification_ttl_seconds' => 259200,
            'subscription.signing.active_key_id' => $this->keyId,
            'subscription.signing.active_private_key' => $privB64,
            'subscription.signing.private_keys' => json_encode([$this->keyId => $privB64], JSON_THROW_ON_ERROR),
        ]);

        app(Ed25519KeyManager::class)->registerPublicKey($this->keyId, $pubB64, true, null, 'TEST', 'Init Ed25519');

        $this->superAdmin = $this->createUser('SU-PERP-1', 'SUPER_ADMIN', 'su-perp@example.com');
        $this->ordinaryAdmin = $this->createUser('ADMIN-PERP-1', 'ADMIN', 'admin-perp@example.com');
        $this->ownerA = $this->createUser('OWN-PERP-A', 'OWNER', 'owner-perp-a@example.com');
        $this->ownerB = $this->createUser('OWN-PERP-B', 'OWNER', 'owner-perp-b@example.com');

        $this->bizA = $this->createBusiness('BIZ-PERP-A', (string) $this->ownerA->id);
        $this->bizB = $this->createBusiness('BIZ-PERP-B', (string) $this->ownerB->id);
    }

    public function test_authorization_requires_platform_superuser_and_pending_payment_grants_no_access(): void
    {
        $payload = [
            'target_business_id' => $this->bizA->id,
            'code' => 'ENT_PERP_A1',
            'name' => 'Enterprise Perpetual Edition',
            'price_paise' => 2500000,
            'currency' => 'INR',
            'features' => ['pos.basic' => true, 'inventory.godowns' => true],
            'limits' => ['max_outlets' => ['value' => 25, 'period' => 'LIFETIME']],
            'assign_immediately' => true,
        ];

        $this->postJson('/api/v1/superuser/plans/perpetual', $payload)->assertStatus(401);

        Sanctum::actingAs($this->ownerA);
        $this->postJson('/api/v1/superuser/plans/perpetual', $payload)->assertStatus(403);

        Sanctum::actingAs($this->ordinaryAdmin);
        $this->postJson('/api/v1/superuser/plans/perpetual', $payload)->assertStatus(403);

        Sanctum::actingAs($this->superAdmin);
        $createRes = $this->postJson('/api/v1/superuser/plans/perpetual', $payload)->assertStatus(201);
        $createRes
            ->assertJsonPath('data.plan.visibility', Plan::VISIBILITY_PRIVATE)
            ->assertJsonPath('data.plan.entitlement_mode', Plan::MODE_PERPETUAL)
            ->assertJsonPath('data.plan.is_perpetual', true)
            ->assertJsonPath('data.plan.duration_seconds', 0)
            ->assertJsonPath('data.assigned_subscription.status', BusinessSubscription::STATUS_PENDING_PAYMENT);

        $planId = (int) $createRes->json('data.plan.id');
        $subId = (string) $createRes->json('data.assigned_subscription.id');

        // Public catalog must never expose perpetual enterprise plans
        Sanctum::actingAs($this->ownerA);
        $this->getJson('/api/v1/subscriptions/plans')
            ->assertStatus(200)
            ->assertJsonMissing(['code' => 'ENT_PERP_A1']);

        // Pending payment grants zero operational entitlement
        $this->getJson("/api/v1/subscriptions/current?business_id={$this->bizA->id}")
            ->assertStatus(200)
            ->assertJsonPath('data.has_active_subscription', false)
            ->assertJsonPath('data.is_perpetual', false);

        // Activating without verified payment fails closed
        try {
            app(SubscriptionLifecycleService::class)->activatePrivateSubscription($this->bizA->id, $subId, (string) $this->superAdmin->id);
            $this->fail('Expected PAYMENT_NOT_VERIFIED.');
        } catch (SubscriptionException $e) {
            $this->assertSame('PAYMENT_NOT_VERIFIED', $e->errorCode);
        }

        // Cross-business assignment/verification must be rejected
        try {
            app(SubscriptionPurchaseService::class)->assignPerpetualPlan($this->bizB->id, $planId, (string) $this->superAdmin->id);
            $this->fail('Expected PRIVATE_PLAN_MISMATCH.');
        } catch (SubscriptionException $e) {
            $this->assertSame('PRIVATE_PLAN_MISMATCH', $e->errorCode);
            $this->assertSame(403, $e->statusCode);
        }

        // Ordinary admin cannot revoke
        Sanctum::actingAs($this->ordinaryAdmin);
        $this->postJson("/api/v1/superuser/businesses/{$this->bizA->id}/perpetual-licenses/{$subId}/revoke", [
            'reason' => 'Unauthorized revoke attempt',
        ])->assertStatus(403);
    }

    public function test_perpetual_activation_signed_payload_72h_offline_cap_idempotency_and_revocation(): void
    {
        Sanctum::actingAs($this->superAdmin);
        $createRes = $this->postJson('/api/v1/superuser/plans/perpetual', [
            'target_business_id' => $this->bizA->id,
            'code' => 'ENT_PERP_FULL',
            'name' => 'Enterprise Perpetual Fixed',
            'price_paise' => 5000000,
            'currency' => 'INR',
            'features' => ['pos.basic' => true, 'inventory.godowns' => true],
            'limits' => ['max_outlets' => ['value' => 10, 'period' => 'LIFETIME']],
            'assign_immediately' => true,
            'idempotency_key' => 'perp-assign-1',
        ])->assertStatus(201);

        $subId = (string) $createRes->json('data.assigned_subscription.id');

        // Assigning again with same idempotency_key is idempotent
        $this->postJson("/api/v1/superuser/businesses/{$this->bizA->id}/perpetual-licenses/assign", [
            'plan_id' => (int) $createRes->json('data.plan.id'),
            'idempotency_key' => 'perp-assign-1',
        ])->assertStatus(201)->assertJsonPath('data.subscription.id', $subId);

        // Verify payment & activate perpetual licence
        $verifyRes = $this->postJson("/api/v1/superuser/businesses/{$this->bizA->id}/perpetual-licenses/{$subId}/verify-payment", [
            'payment_reference' => 'NEFT-ENT-2026-001',
            'reason' => 'Enterprise PO #889 settled',
            'idempotency_key' => 'perp-verify-1',
        ])->assertStatus(200);

        $verifyRes
            ->assertJsonPath('data.payment.payment_type', SubscriptionPayment::TYPE_ENTERPRISE_PERPETUAL)
            ->assertJsonPath('data.payment.status', SubscriptionPayment::STATUS_VERIFIED)
            ->assertJsonPath('data.subscription.status', BusinessSubscription::STATUS_ACTIVE)
            ->assertJsonPath('data.subscription.entitlement_mode_snapshot', Plan::MODE_PERPETUAL)
            ->assertJsonPath('data.subscription.expires_at', null);

        // Retry with same idempotency_key returns idempotently without creating second payment
        $this->postJson("/api/v1/superuser/businesses/{$this->bizA->id}/perpetual-licenses/{$subId}/verify-payment", [
            'payment_reference' => 'NEFT-ENT-2026-001',
            'idempotency_key' => 'perp-verify-1',
        ])->assertStatus(200);
        $this->assertSame(1, SubscriptionPayment::where('business_id', $this->bizA->id)->count());

        // Customer status shows perpetual entitlement with null expires_at and strict snapshotted features only (no implicit hosting/support/upgrades)
        Sanctum::actingAs($this->ownerA);
        $currentRes = $this->getJson("/api/v1/subscriptions/current?business_id={$this->bizA->id}")
            ->assertStatus(200);
        $currentRes
            ->assertJsonPath('data.has_active_subscription', true)
            ->assertJsonPath('data.status', 'ACTIVE')
            ->assertJsonPath('data.entitlement_mode', Plan::MODE_PERPETUAL)
            ->assertJsonPath('data.is_perpetual', true)
            ->assertJsonPath('data.active_subscription.expires_at', null)
            ->assertJsonPath('data.features', ['inventory.godowns' => true, 'pos.basic' => true]);
        $this->assertArrayNotHasKey('hosting.included', $currentRes->json('data.features'));
        $this->assertArrayNotHasKey('support.included', $currentRes->json('data.features'));
        $this->assertArrayNotHasKey('upgrades.included', $currentRes->json('data.features'));

        // Does NOT expire even +10 years in the future
        $future = CarbonImmutable::now('UTC')->addYears(10);
        $futureResolved = app(SubscriptionEntitlementService::class)->resolveForBusiness($this->bizA->id, $future);
        $this->assertTrue($futureResolved['has_active_subscription']);
        $this->assertTrue($futureResolved['is_perpetual']);

        // Issue signed offline Ed25519 token -> explicit schema_version 2 + entitlement_mode PERPETUAL + expires_at null
        $licRes = $this->postJson('/api/v1/subscriptions/license/verify', [
            'business_id' => $this->bizA->id,
            'idempotency_key' => 'perp-lic-1',
        ])->assertStatus(200);

        $licRes
            ->assertJsonPath('data.license.is_perpetual', true)
            ->assertJsonPath('data.license.expires_at', null);

        $canonical = (string) $licRes->json('data.license.canonical_payload');
        $signature = (string) $licRes->json('data.license.signature_base64');
        $decoded = app(LicensePayloadCanonicalizer::class)->decodeAndValidate($canonical);
        $this->assertSame(2, $decoded['schema_version']);
        $this->assertSame(Plan::MODE_PERPETUAL, $decoded['entitlement_mode']);
        $this->assertNull($decoded['expires_at']);
        $this->assertSame(259200, $decoded['offline_verification_ttl_seconds']);

        // Offline verification passes within 72h and fails strictly at >= 72h (259200s)
        $issuedAt = CarbonImmutable::createFromTimestampUTC((int) $decoded['issued_at']);
        $verifier = app(SubscriptionLicenseVerifier::class);
        $this->assertTrue($verifier->verify($canonical, $signature, $issuedAt->addHours(71))['valid']);

        $expiredOffline = $verifier->verify($canonical, $signature, $issuedAt->addSeconds(259200));
        $this->assertFalse($expiredOffline['valid']);
        $this->assertSame('OFFLINE_VERIFICATION_WINDOW_EXPIRED', $expiredOffline['error_code']);

        // Online verification without offline TTL cap (enforceOfflineWindow: false) works across long-running perpetual state
        $this->assertTrue($verifier->verify($canonical, $signature, $issuedAt->addDays(30), false)['valid']);

        // Tampering schema_version or expires_at fails closed
        $tampered = $decoded;
        $tampered['schema_version'] = 1;
        $tamperedBytes = json_encode($tampered, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $this->assertFalse($verifier->verify($tamperedBytes, $signature, $issuedAt->addMinutes(5))['valid']);

        // SuperUser revocation invalidates entitlement and issued licence tokens with audit trail
        Sanctum::actingAs($this->superAdmin);
        $this->postJson("/api/v1/superuser/businesses/{$this->bizA->id}/perpetual-licenses/{$subId}/revoke", [
            'reason' => 'Contract chargeback',
        ])->assertStatus(200)->assertJsonPath('data.subscription.status', BusinessSubscription::STATUS_CANCELLED);

        // Idempotent repeat revocation
        $this->postJson("/api/v1/superuser/businesses/{$this->bizA->id}/perpetual-licenses/{$subId}/revoke", [
            'reason' => 'Duplicate revoke callback',
        ])->assertStatus(200);

        $this->assertSame(
            'PERPETUAL_LICENSE_REVOKED_ADMIN',
            SubscriptionAuditLog::where('business_id', $this->bizA->id)->orderByDesc('id')->where('event_type', 'PERPETUAL_LICENSE_REVOKED_ADMIN')->value('event_type')
        );

        $afterRevoke = $verifier->verify($canonical, $signature, $issuedAt->addMinutes(10));
        $this->assertFalse($afterRevoke['valid']);
        $this->assertSame('LICENSE_REVOKED', $afterRevoke['error_code']);

        Sanctum::actingAs($this->ownerA);
        $this->getJson("/api/v1/subscriptions/current?business_id={$this->bizA->id}")
            ->assertStatus(200)
            ->assertJsonPath('data.has_active_subscription', false);
    }

    public function test_conflict_rules_with_public_queue_duration_plans_and_superseded_refresh(): void
    {
        $t0 = CarbonImmutable::now('UTC');
        $publicPlan = Plan::create([
            'code' => 'PUB_30D_PERP_TEST',
            'name' => 'Public 30d',
            'visibility' => Plan::VISIBILITY_PUBLIC,
            'entitlement_mode' => Plan::MODE_DURATION,
            'price_paise' => 19900,
            'currency' => 'INR',
            'duration_seconds' => 86400 * 30,
            'plan_version' => 1,
            'is_active' => true,
        ]);
        PlanFeature::create(['plan_id' => $publicPlan->id, 'feature_key' => 'pos.basic', 'is_enabled' => true]);
        PlanLimit::create(['plan_id' => $publicPlan->id, 'limit_key' => 'max_outlets', 'limit_value' => 2, 'limit_period' => 'LIFETIME']);

        $purchases = app(SubscriptionPurchaseService::class);
        $pub1 = $purchases->purchasePublicPlan($this->bizA->id, $publicPlan->id, 'OWNER', (string) $this->ownerA->id, 'ptm_pub_1', SubscriptionPayment::GATEWAY_PAYTM, 'pub-q-1', $t0)['subscription'];
        $pub2 = $purchases->purchasePublicPlan($this->bizA->id, $publicPlan->id, 'OWNER', (string) $this->ownerA->id, 'ptm_pub_2', SubscriptionPayment::GATEWAY_PAYTM, 'pub-q-2', $t0->addMinute())['subscription'];

        // Verify duration schema_version 1 remains intact for public subscription
        $pubToken = app(SubscriptionLicenseService::class)->issueForBusiness($this->bizA->id, 'OWNER', (string) $this->ownerA->id, 'lic-pub-1', $t0->addMinutes(2));
        $pubDecoded = app(LicensePayloadCanonicalizer::class)->decodeAndValidate((string) $pubToken->signed_payload);
        $this->assertSame(1, $pubDecoded['schema_version']);
        $this->assertArrayNotHasKey('entitlement_mode', $pubDecoded);

        // Create & verify perpetual while pub1 is ACTIVE -> defers to SCHEDULED behind pub1 (D1)
        Sanctum::actingAs($this->superAdmin);
        $perpPlanRes = $this->postJson('/api/v1/superuser/plans/perpetual', [
            'target_business_id' => $this->bizA->id,
            'code' => 'ENT_PERP_DEF',
            'name' => 'Enterprise Deferred',
            'price_paise' => 4500000,
            'currency' => 'INR',
            'features' => ['pos.basic' => true, 'pos.barcode' => true],
            'assign_immediately' => true,
        ])->assertStatus(201);
        $perpSubId = (string) $perpPlanRes->json('data.assigned_subscription.id');

        $this->postJson("/api/v1/superuser/businesses/{$this->bizA->id}/perpetual-licenses/{$perpSubId}/verify-payment", [
            'payment_reference' => 'UTR-DEF-1',
            'idempotency_key' => 'ver-def-1',
        ])->assertStatus(200)->assertJsonPath('data.subscription.status', BusinessSubscription::STATUS_SCHEDULED);

        $this->assertSame(BusinessSubscription::STATUS_ACTIVE, $pub1->fresh()->status);
        $this->assertSame(BusinessSubscription::STATUS_UNUSED, $pub2->fresh()->status);

        // Cannot schedule a second perpetual licence while first perpetual is SCHEDULED
        $secondPerp = Plan::create([
            'code' => 'ENT_PERP_2',
            'name' => 'Second Perpetual',
            'visibility' => Plan::VISIBILITY_PRIVATE,
            'entitlement_mode' => Plan::MODE_PERPETUAL,
            'target_business_id' => $this->bizA->id,
            'price_paise' => 6000000,
            'currency' => 'INR',
            'duration_seconds' => 0,
            'plan_version' => 1,
            'is_active' => true,
        ]);
        try {
            $purchases->verifyAndActivatePerpetualLicense($this->bizA->id, $secondPerp->id, (string) $this->superAdmin->id, 'UTR-DEF-2', null, 'Duplicate perpetual', 'ver-def-2');
            $this->fail('Expected PERPETUAL_LICENSE_ALREADY_SCHEDULED.');
        } catch (SubscriptionException $e) {
            $this->assertSame('PERPETUAL_LICENSE_ALREADY_SCHEDULED', $e->errorCode);
            $this->assertSame(409, $e->statusCode);
        }

        // Advance past pub1's 30d expiry -> pub1 expires, perpetual activates permanently with expires_at=null and pauses pub2!
        $afterPub1 = $t0->addDays(31);
        $resolved = app(SubscriptionEntitlementService::class)->resolveForBusiness($this->bizA->id, $afterPub1);
        $this->assertTrue($resolved['has_active_subscription']);
        $this->assertTrue($resolved['is_perpetual']);
        $this->assertNull($resolved['active_subscription']['expires_at']);
        $this->assertSame(BusinessSubscription::STATUS_EXPIRED, $pub1->fresh()->status);
        $this->assertSame(BusinessSubscription::STATUS_ACTIVE, BusinessSubscription::find($perpSubId)->status);
        $this->assertSame(BusinessSubscription::STATUS_PAUSED, $pub2->fresh()->status);
        $this->assertSame($perpSubId, $pub2->fresh()->paused_by_subscription_id);

        // Customer switching & new public purchases are blocked while perpetual is active
        Sanctum::actingAs($this->ownerA);
        $this->postJson('/api/v1/subscriptions/switch-now', [
            'business_id' => $this->bizA->id,
            'target_subscription_id' => $pub2->id,
            'confirm' => true,
        ])->assertStatus(403)->assertJsonPath('code', 'PERPETUAL_LICENSE_SWITCH_PROHIBITED');

        try {
            $purchases->initiatePublicPurchase($this->bizA->id, $publicPlan->id, 'OWNER', (string) $this->ownerA->id, SubscriptionPayment::GATEWAY_PAYTM, 'pub-after-perp');
            $this->fail('Expected PERPETUAL_LICENSE_ACTIVE.');
        } catch (SubscriptionException $e) {
            $this->assertSame('PERPETUAL_LICENSE_ACTIVE', $e->errorCode);
            $this->assertSame(409, $e->statusCode);
        }

        // Cannot activate another perpetual/private plan while perpetual is active
        try {
            $purchases->verifyAndActivatePerpetualLicense($this->bizA->id, $secondPerp->id, (string) $this->superAdmin->id, 'UTR-ACT-2', null, 'Conflict', 'ver-act-2');
            $this->fail('Expected PERPETUAL_LICENSE_ALREADY_ACTIVE.');
        } catch (SubscriptionException $e) {
            $this->assertSame('PERPETUAL_LICENSE_ALREADY_ACTIVE', $e->errorCode);
            $this->assertSame(409, $e->statusCode);
        }

        // Verify superseded perpetual token refreshes cleanly to newer active perpetual token
        $licSvc = app(SubscriptionLicenseService::class);
        $v1 = $licSvc->issueForBusiness($this->bizA->id, 'OWNER', (string) $this->ownerA->id, 'perp-iss-v1', $afterPub1);
        $v2 = $licSvc->issueForBusiness($this->bizA->id, 'OWNER', (string) $this->ownerA->id, 'perp-iss-v2', $afterPub1->addMinute());
        $refreshed = $licSvc->verifyAndRefreshForBusiness($this->bizA->id, 'OWNER', (string) $this->ownerA->id, (string) $v1->signed_payload, (string) $v1->signature_base64, 'perp-ref-1', $afterPub1->addMinutes(2));
        $this->assertSame((string) $v2->id, (string) $refreshed->id);
        $this->assertNull($refreshed->subscription_expires_at);

        // Revoking perpetual resumes paused public queue (pub2 becomes ACTIVE after perpetual revocation)
        Sanctum::actingAs($this->superAdmin);
        $this->postJson("/api/v1/superuser/businesses/{$this->bizA->id}/perpetual-licenses/{$perpSubId}/revoke", [
            'reason' => 'Licence revoked by agreement',
        ])->assertStatus(200);
        $this->assertSame(BusinessSubscription::STATUS_ACTIVE, $pub2->fresh()->status);

        // Regression: revoked/cancelled perpetual licence cannot be reactivated via verify-payment
        $paymentsBeforeRevokedVerify = SubscriptionPayment::query()
            ->where('business_subscription_id', $perpSubId)
            ->count();
        $this->postJson("/api/v1/superuser/businesses/{$this->bizA->id}/perpetual-licenses/{$perpSubId}/verify-payment", [
            'payment_reference' => 'UTR-AFTER-REVOKE',
            'idempotency_key' => 'ver-after-revoke-1',
        ])->assertStatus(409)->assertJsonPath('code', 'INVALID_TRANSITION');
        $this->assertSame(BusinessSubscription::STATUS_CANCELLED, BusinessSubscription::find($perpSubId)->status);
        $this->assertSame(
            $paymentsBeforeRevokedVerify,
            SubscriptionPayment::query()->where('business_subscription_id', $perpSubId)->count(),
        );
    }

    public function test_scheduled_perpetual_cannot_be_double_verified_with_different_reference(): void
    {
        $t0 = CarbonImmutable::now('UTC')->subMinutes(10);
        $publicPlan = Plan::create([
            'code' => 'PUB_SCH_GUARD',
            'name' => 'Public 30d',
            'visibility' => Plan::VISIBILITY_PUBLIC,
            'entitlement_mode' => Plan::MODE_DURATION,
            'price_paise' => 49900,
            'currency' => 'INR',
            'duration_seconds' => 30 * 86400,
            'plan_version' => 1,
            'is_active' => true,
        ]);
        PlanFeature::create(['plan_id' => $publicPlan->id, 'feature_key' => 'pos.basic', 'is_enabled' => true]);

        $purchases = app(SubscriptionPurchaseService::class);
        $purchases->purchasePublicPlan(
            $this->bizA->id,
            $publicPlan->id,
            'OWNER',
            (string) $this->ownerA->id,
            'ptm_sch_pub_1',
            SubscriptionPayment::GATEWAY_PAYTM,
            'sch-pub-1',
            $t0,
        );

        Sanctum::actingAs($this->superAdmin);
        $perpPlanRes = $this->postJson('/api/v1/superuser/plans/perpetual', [
            'target_business_id' => $this->bizA->id,
            'code' => 'ENT_PERP_SCH_GUARD',
            'name' => 'Enterprise Scheduled Guard',
            'price_paise' => 3500000,
            'currency' => 'INR',
            'features' => ['pos.basic' => true],
            'assign_immediately' => true,
        ])->assertStatus(201);
        $perpSubId = (string) $perpPlanRes->json('data.assigned_subscription.id');

        $this->postJson("/api/v1/superuser/businesses/{$this->bizA->id}/perpetual-licenses/{$perpSubId}/verify-payment", [
            'payment_reference' => 'UTR-SCH-FIRST',
            'idempotency_key' => 'ver-sch-1',
        ])->assertStatus(200)->assertJsonPath('data.subscription.status', BusinessSubscription::STATUS_SCHEDULED);

        $this->postJson("/api/v1/superuser/businesses/{$this->bizA->id}/perpetual-licenses/{$perpSubId}/verify-payment", [
            'payment_reference' => 'UTR-SCH-SECOND',
            'idempotency_key' => 'ver-sch-2',
        ])->assertStatus(409)->assertJsonPath('code', 'INVALID_TRANSITION');

        $this->assertSame(
            1,
            SubscriptionPayment::query()->where('business_subscription_id', $perpSubId)->count(),
        );
        $this->assertSame(BusinessSubscription::STATUS_SCHEDULED, BusinessSubscription::find($perpSubId)->status);
    }

    private function createUser(string $id, string $role, string $email): User
    {
        $user = new User;
        $user->forceFill([
            'id' => $id,
            'name' => $id,
            'email' => $email,
            'role' => $role,
            'status' => 'ACTIVE',
            'password' => 'hashed-secret',
            'is_active' => true,
        ]);
        $user->save();

        return $user;
    }

    private function createBusiness(string $id, string $ownerUid): Business
    {
        $business = new Business;
        $business->forceFill([
            'id' => $id,
            'name' => "Store {$id}",
            'owner_uid' => $ownerUid,
            'status' => 'ACTIVE',
            'is_deleted' => false,
            'payload' => ['businessId' => $id, 'fields' => ['ownerUid' => $ownerUid]],
        ]);
        $business->save();

        return $business;
    }
}
