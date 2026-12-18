<?php

namespace Tests\Feature;

use App\Exceptions\SubscriptionException;
use App\Models\Business;
use App\Models\BusinessLicenseToken;
use App\Models\BusinessSubscription;
use App\Models\LicenseSigningKey;
use App\Models\Plan;
use App\Models\PlanFeature;
use App\Models\PlanLimit;
use App\Models\SubscriptionAuditLog;
use App\Models\User;
use App\Services\Subscription\Ed25519KeyManager;
use App\Services\Subscription\SubscriptionLicenseService;
use App\Services\Subscription\SubscriptionLicenseVerifier;
use App\Services\Subscription\SubscriptionPurchaseService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use RuntimeException;
use Tests\TestCase;

class Phase62LicenseSecurityReviewTest extends TestCase
{
    private string $key1Id = 'p62-key-1';

    private string $pub1B64 = '';

    private string $sec1B64 = '';

    private string $key2Id = 'p62-key-2';

    private string $pub2B64 = '';

    private string $sec2B64 = '';

    protected function setUp(): void
    {
        parent::setUp();

        $this->createMinimalTables();

        (require database_path('migrations/2026_12_10_000001_create_subscription_plans_tables.php'))->up();
        (require database_path('migrations/2026_12_10_000002_create_business_subscriptions_and_snapshots_tables.php'))->up();
        (require database_path('migrations/2026_12_10_000003_create_subscription_overrides_payments_audit_and_licenses_tables.php'))->up();
        (require database_path('migrations/2026_12_10_000004_add_signing_active_slot_and_license_idempotency.php'))->up();
        (require database_path('migrations/2026_12_10_000005_create_subscription_gateway_tables.php'))->up();
        (require database_path('migrations/2026_12_10_000006_add_lifecycle_state_to_business_license_tokens.php'))->up();

        $kp1 = sodium_crypto_sign_keypair();
        $this->sec1B64 = base64_encode(sodium_crypto_sign_secretkey($kp1));
        $this->pub1B64 = base64_encode(sodium_crypto_sign_publickey($kp1));
        sodium_memzero($kp1);

        $kp2 = sodium_crypto_sign_keypair();
        $this->sec2B64 = base64_encode(sodium_crypto_sign_secretkey($kp2));
        $this->pub2B64 = base64_encode(sodium_crypto_sign_publickey($kp2));
        sodium_memzero($kp2);

        config([
            'subscription.signing.active_key_id' => $this->key1Id,
            'subscription.signing.active_private_key' => $this->sec1B64,
            'subscription.signing.private_keys' => json_encode([
                $this->key1Id => $this->sec1B64,
                $this->key2Id => $this->sec2B64,
            ], JSON_THROW_ON_ERROR),
        ]);

        app(Ed25519KeyManager::class)->registerPublicKey($this->key1Id, $this->pub1B64, true, null, 'TEST_SETUP', 'Phase 6.2 init');
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    private function createMinimalTables(): void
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

        Schema::create('personal_access_tokens', function (Blueprint $table): void {
            $table->id();
            $table->string('tokenable_type');
            $table->string('tokenable_id', 100);
            $table->text('name');
            $table->string('token', 64)->unique();
            $table->text('abilities')->nullable();
            $table->timestamp('last_used_at')->nullable();
            $table->timestamp('expires_at')->nullable();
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
            $table->string('category')->default('MODULE');
            $table->boolean('is_enabled')->default(true);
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

    /**
     * @return array{business: Business, plan: Plan, subscription: BusinessSubscription}
     */
    private function createSubscribedBusiness(string $bizId, string $ownerId, CarbonImmutable $nowUtc, int $durationSeconds = 2592000): array
    {
        $biz = new Business;
        $biz->forceFill([
            'id' => $bizId,
            'owner_uid' => $ownerId,
            'name' => "Biz {$bizId}",
            'status' => 'ACTIVE',
            'is_deleted' => 0,
            'payload' => ['businessId' => $bizId, 'ownerUid' => $ownerId],
        ]);
        $biz->save();

        $plan = Plan::create([
            'code' => 'P62_'.Str::upper(substr(md5($bizId), 0, 8)),
            'name' => 'Phase 6.2 Plan',
            'visibility' => Plan::VISIBILITY_PUBLIC,
            'price_paise' => 49900,
            'currency' => 'INR',
            'duration_seconds' => $durationSeconds,
            'plan_version' => 1,
            'is_active' => true,
        ]);
        PlanFeature::create(['plan_id' => $plan->id, 'feature_key' => 'pos.basic', 'is_enabled' => true]);
        PlanLimit::create(['plan_id' => $plan->id, 'limit_key' => 'max_outlets', 'limit_value' => 2, 'limit_period' => 'LIFETIME']);

        /** @var SubscriptionPurchaseService $purchases */
        $purchases = app(SubscriptionPurchaseService::class);
        $res = $purchases->purchasePublicPlan($bizId, (int) $plan->id, 'OWNER', $ownerId, 'pay_'.$bizId, 'RAZORPAY', 'idem_'.$bizId, $nowUtc);

        return ['business' => $biz, 'plan' => $plan, 'subscription' => $res['subscription']];
    }

    public function test_review_a_explicit_supersession_state_audit_independence_and_post_supersession_revocation(): void
    {
        $t0 = CarbonImmutable::create(2026, 12, 10, 10, 0, 0, 'UTC');
        CarbonImmutable::setTestNow($t0);

        $admin = $this->createUser('P62-SA-1', 'SUPER_ADMIN');
        $owner = $this->createUser('P62-OWN-1', 'OWNER');
        ['subscription' => $sub1] = $this->createSubscribedBusiness('BIZ-P62-A', $owner->id, $t0);

        /** @var SubscriptionLicenseService $licenses */
        $licenses = app(SubscriptionLicenseService::class);
        /** @var SubscriptionLicenseVerifier $verifier */
        $verifier = app(SubscriptionLicenseVerifier::class);

        $v1 = $licenses->issueForBusiness('BIZ-P62-A', 'OWNER', $owner->id, 'k-v1', $t0);
        $v2 = $licenses->issueForBusiness('BIZ-P62-A', 'OWNER', $owner->id, 'k-v2', $t0->addMinutes(5));

        $v1Fresh = $v1->fresh();
        $v2Fresh = $v2->fresh();
        $this->assertSame(BusinessLicenseToken::STATE_SUPERSEDED, $v1Fresh->lifecycleState());
        $this->assertSame((string) $v2Fresh->id, (string) $v1Fresh->superseded_by_token_id);
        $this->assertSame(BusinessLicenseToken::STATE_ACTIVE, $v2Fresh->lifecycleState());
        $this->assertTrue($v1Fresh->isSuperseded());
        $this->assertFalse($v1Fresh->isExplicitlyRevoked());

        // Strict verification ALWAYS rejects superseded tokens.
        $strictV1 = $verifier->verify($v1Fresh->signed_payload, $v1Fresh->signature_base64, $t0->addMinutes(6));
        $this->assertFalse($strictV1['valid']);
        $this->assertSame('LICENSE_REVOKED', $strictV1['error_code']);

        // 1. Prune/delete ALL subscription audit logs: clean SUPERSEDED v1 STILL refreshes,
        // and explicitly REVOKED token remains REJECTED even without audit evidence!
        $vRevokedAfterAuditDelete = $licenses->issueForBusiness('BIZ-P62-A', 'OWNER', $owner->id, 'k-v3', $t0->addMinutes(10));
        $v4Active = $licenses->issueForBusiness('BIZ-P62-A', 'OWNER', $owner->id, 'k-v4', $t0->addMinutes(15));
        $licenses->revokeLicense('BIZ-P62-A', (string) $vRevokedAfterAuditDelete->id, 'SUPERUSER', $admin->id, 'Superseded by token_version 99 spoof-reason', $t0->addMinutes(16));

        $this->assertSame(BusinessLicenseToken::STATE_REVOKED, $vRevokedAfterAuditDelete->fresh()->lifecycleState());
        $this->assertTrue($vRevokedAfterAuditDelete->fresh()->isExplicitlyRevoked());

        // Simulate missing/archived audit history by deleting all subscription_audit_logs directly in DB.
        DB::table('subscription_audit_logs')->where('business_id', 'BIZ-P62-A')->delete();
        $this->assertSame(0, SubscriptionAuditLog::where('business_id', 'BIZ-P62-A')->count());

        Sanctum::actingAs($owner);
        // Clean SUPERSEDED v1 refreshes to v4 even with zero audit rows.
        $resV1Refresh = $this->postJson('/api/v1/subscriptions/license/verify', [
            'business_id' => 'BIZ-P62-A',
            'canonical_payload' => $v1Fresh->signed_payload,
            'signature_base64' => $v1Fresh->signature_base64,
            // Attempt client-controlled spoof fields: server ignores them.
            'lifecycle_state' => 'ACTIVE',
            'superseded' => true,
        ])->assertStatus(200);
        $this->assertSame((string) $v4Active->id, $resV1Refresh->json('data.license.license_id'));
        $this->assertSame(BusinessLicenseToken::STATE_ACTIVE, $resV1Refresh->json('data.license.lifecycle_state'));

        // Revoked token MUST stay permanently rejected even when audit logs were deleted AND reason started with 'Superseded by...'!
        $this->postJson('/api/v1/subscriptions/license/verify', [
            'business_id' => 'BIZ-P62-A',
            'canonical_payload' => $vRevokedAfterAuditDelete->signed_payload,
            'signature_base64' => $vRevokedAfterAuditDelete->signature_base64,
        ])->assertStatus(403)->assertJsonPath('code', 'LICENSE_REVOKED');

        // 2. Post-supersession explicit revocation: revoke v1 AFTER it was already SUPERSEDED -> transitions permanently to REVOKED!
        $revokedV1 = $licenses->revokeLicense('BIZ-P62-A', (string) $v1Fresh->id, 'SUPERUSER', $admin->id, 'Stolen terminal A', $t0->addMinutes(20));
        $this->assertSame(BusinessLicenseToken::STATE_REVOKED, $revokedV1->lifecycleState());
        $this->assertNull($revokedV1->superseded_by_token_id);
        $this->assertSame('Stolen terminal A', $revokedV1->revocation_reason);
        $this->assertTrue(SubscriptionAuditLog::where('business_id', 'BIZ-P62-A')->where('event_type', 'LICENSE_REVOKED')->exists());

        // Idempotent second revoke call returns REVOKED without extra audit entry.
        $auditCountBefore = SubscriptionAuditLog::where('business_id', 'BIZ-P62-A')->where('event_type', 'LICENSE_REVOKED')->count();
        $licenses->revokeLicense('BIZ-P62-A', (string) $v1Fresh->id, 'SUPERUSER', $admin->id, 'Second revoke', $t0->addMinutes(21));
        $this->assertSame($auditCountBefore, SubscriptionAuditLog::where('business_id', 'BIZ-P62-A')->where('event_type', 'LICENSE_REVOKED')->count());

        // v1 is now permanently blocked from refresh even while v4 is ACTIVE.
        $this->postJson('/api/v1/subscriptions/license/verify', [
            'business_id' => 'BIZ-P62-A',
            'canonical_payload' => $v1Fresh->signed_payload,
            'signature_base64' => $v1Fresh->signature_base64,
        ])->assertStatus(403)->assertJsonPath('code', 'LICENSE_REVOKED');

        // 3. Suspension transitions BOTH ACTIVE and SUPERSEDED tokens to INVALIDATED; restoring & issuing v5 leaves them INVALIDATED.
        $v2Refreshed = $v2Fresh->fresh();
        $this->assertSame(BusinessLicenseToken::STATE_SUPERSEDED, $v2Refreshed->lifecycleState());

        Sanctum::actingAs($admin);
        $this->postJson('/api/v1/superuser/businesses/BIZ-P62-A/subscriptions/suspend', ['reason' => 'Compliance freeze'])->assertStatus(200);
        $this->assertSame(BusinessLicenseToken::STATE_INVALIDATED, $v2Refreshed->fresh()->lifecycleState());
        $this->assertSame(BusinessLicenseToken::STATE_INVALIDATED, $v4Active->fresh()->lifecycleState());
        $this->assertSame(BusinessLicenseToken::STATE_REVOKED, $v1Fresh->fresh()->lifecycleState());

        $this->postJson('/api/v1/superuser/businesses/BIZ-P62-A/subscriptions/restore', ['reason' => 'Hold lifted'])->assertStatus(200);
        $v5AfterRestore = $licenses->issueForBusiness('BIZ-P62-A', 'OWNER', $owner->id, 'k-v5-restore', $t0->addMinutes(30));
        $this->assertSame(5, (int) $v5AfterRestore->token_version);

        // Pre-suspension v2 (INVALIDATED) CANNOT refresh into v5.
        Sanctum::actingAs($owner);
        $this->postJson('/api/v1/subscriptions/license/verify', [
            'business_id' => 'BIZ-P62-A',
            'canonical_payload' => $v2Refreshed->signed_payload,
            'signature_base64' => $v2Refreshed->signature_base64,
        ])->assertStatus(403)->assertJsonPath('code', 'LICENSE_REVOKED');
    }

    public function test_review_b_and_e_repeated_supersession_v3_v4_v5_and_isolation(): void
    {
        $t0 = CarbonImmutable::create(2026, 12, 10, 10, 0, 0, 'UTC');
        CarbonImmutable::setTestNow($t0);

        $admin = $this->createUser('P62-SA-B', 'SUPER_ADMIN');
        $ownerA = $this->createUser('P62-OWN-BA', 'OWNER');
        $ownerB = $this->createUser('P62-OWN-BB', 'OWNER');

        ['plan' => $planA, 'subscription' => $sub1] = $this->createSubscribedBusiness('BIZ-P62-B', $ownerA->id, $t0, 86400);
        $this->createSubscribedBusiness('BIZ-P62-OTHER', $ownerB->id, $t0, 86400);

        /** @var SubscriptionPurchaseService $purchases */
        $purchases = app(SubscriptionPurchaseService::class);
        $queuedRes = $purchases->purchasePublicPlan('BIZ-P62-B', (int) $planA->id, 'OWNER', $ownerA->id, 'pay_q2', 'RAZORPAY', 'idem_q2', $t0->addMinute());
        $sub2 = $queuedRes['subscription'];
        $this->assertSame(BusinessSubscription::STATUS_UNUSED, $sub2->status);

        // Queued entitlement cannot prematurely receive an active license if sub1 were cancelled.
        /** @var SubscriptionLicenseService $licenses */
        $licenses = app(SubscriptionLicenseService::class);
        $v1 = $licenses->issueForBusiness('BIZ-P62-B', 'OWNER', $ownerA->id, 'gen-1', $t0->addMinutes(2));
        $v2 = $licenses->issueForBusiness('BIZ-P62-B', 'OWNER', $ownerA->id, 'gen-2', $t0->addMinutes(3));
        $v3 = $licenses->issueForBusiness('BIZ-P62-B', 'OWNER', $ownerA->id, 'gen-3', $t0->addMinutes(4));
        $v4 = $licenses->issueForBusiness('BIZ-P62-B', 'OWNER', $ownerA->id, 'gen-4', $t0->addMinutes(5));
        $v5 = $licenses->issueForBusiness('BIZ-P62-B', 'OWNER', $ownerA->id, 'gen-5', $t0->addMinutes(6));

        $origExpiresIso = $sub1->expires_at->utc()->toIso8601String();

        Sanctum::actingAs($ownerA);
        // Terminal holding v3 receives authoritative v5 (no rollback to v4, no new version 6, no expiry extension).
        CarbonImmutable::setTestNow($t0->addHours(1));
        $r3 = $this->postJson('/api/v1/subscriptions/license/verify', [
            'business_id' => 'BIZ-P62-B',
            'canonical_payload' => $v3->signed_payload,
            'signature_base64' => $v3->signature_base64,
        ])->assertStatus(200);
        $this->assertSame((string) $v5->id, $r3->json('data.license.license_id'));
        $this->assertSame(5, $r3->json('data.license.token_version'));
        $this->assertSame($origExpiresIso, $r3->json('data.license.expires_at'));
        $this->assertSame(5, (int) BusinessLicenseToken::where('business_id', 'BIZ-P62-B')->max('token_version'));

        // Terminal holding v4 ALSO converges on v5 idempotently.
        $r4 = $this->postJson('/api/v1/subscriptions/license/verify', [
            'business_id' => 'BIZ-P62-B',
            'canonical_payload' => $v4->signed_payload,
            'signature_base64' => $v4->signature_base64,
        ])->assertStatus(200);
        $this->assertSame((string) $v5->id, $r4->json('data.license.license_id'));
        $this->assertSame(5, $r4->json('data.license.token_version'));
        $this->assertSame(5, (int) BusinessLicenseToken::where('business_id', 'BIZ-P62-B')->max('token_version'));

        // Explicitly revoking v3 between generations blocks v3 while untouched v4 still converges on v5.
        $licenses->revokeLicense('BIZ-P62-B', (string) $v3->id, 'SUPERUSER', $admin->id, 'Compromised terminal 3', $t0->addHours(2));
        $this->postJson('/api/v1/subscriptions/license/verify', [
            'business_id' => 'BIZ-P62-B',
            'canonical_payload' => $v3->signed_payload,
            'signature_base64' => $v3->signature_base64,
        ])->assertStatus(403)->assertJsonPath('code', 'LICENSE_REVOKED');
        $this->postJson('/api/v1/subscriptions/license/verify', [
            'business_id' => 'BIZ-P62-B',
            'canonical_payload' => $v4->signed_payload,
            'signature_base64' => $v4->signature_base64,
        ])->assertStatus(200)->assertJsonPath('data.license.token_version', 5);

        // Unauthorized user / cross-business user rejected.
        $this->actingAs($ownerB)->postJson('/api/v1/subscriptions/license/verify', [
            'business_id' => 'BIZ-P62-B',
            'canonical_payload' => $v4->signed_payload,
            'signature_base64' => $v4->signature_base64,
        ])->assertStatus(403);

        // Private plan deferral (D1) does NOT prematurely alter active public subscription or allow cross-sub leakage.
        Sanctum::actingAs($admin);
        $privRes = $this->postJson('/api/v1/superuser/plans/private', [
            'target_business_id' => 'BIZ-P62-B',
            'code' => 'P62_PRIV_DEF',
            'name' => 'Private Deferred',
            'price_paise' => 150000,
            'duration_seconds' => 86400,
            'features' => ['pos.basic' => true, 'gst.einvoice' => true],
            'limits' => ['max_outlets' => ['value' => 10, 'period' => 'LIFETIME']],
            'assign_immediately' => true,
        ])->assertStatus(201);
        $privSubId = (string) $privRes->json('data.assigned_subscription.id');
        $this->postJson("/api/v1/superuser/businesses/BIZ-P62-B/subscriptions/{$privSubId}/verify-private-payment", [
            'payment_reference' => 'priv_pay_62',
            'reason' => 'Verified offline bank transfer',
        ])->assertStatus(200);
        $this->postJson("/api/v1/superuser/businesses/BIZ-P62-B/subscriptions/{$privSubId}/activate-private", [
            'reason' => 'Defer per D1',
        ])->assertStatus(200)->assertJsonPath('data.subscription.status', BusinessSubscription::STATUS_SCHEDULED);

        Sanctum::actingAs($ownerA);
        $r4DuringDeferral = $this->postJson('/api/v1/subscriptions/license/verify', [
            'business_id' => 'BIZ-P62-B',
            'canonical_payload' => $v4->signed_payload,
            'signature_base64' => $v4->signature_base64,
        ])->assertStatus(200);
        $this->assertSame((string) $sub1->id, $r4DuringDeferral->json('data.license.business_subscription_id'));

        // Switch Now to queued sub2 invalidates all sub1 tokens (v4, v5); old sub1 token CANNOT refresh into sub2!
        $this->postJson('/api/v1/subscriptions/switch-now', [
            'business_id' => 'BIZ-P62-B',
            'target_subscription_id' => (string) $sub2->id,
            'confirm' => true,
            'reason' => 'Switch test',
        ])->assertStatus(200);

        $this->assertSame(BusinessLicenseToken::STATE_INVALIDATED, $v4->fresh()->lifecycleState());
        $this->assertSame(BusinessLicenseToken::STATE_INVALIDATED, $v5->fresh()->lifecycleState());

        $sub2Token = $licenses->issueForBusiness('BIZ-P62-B', 'OWNER', $ownerA->id, 'sub2-v1', $t0->addHours(3));
        $this->assertSame((string) $sub2->id, (string) $sub2Token->business_subscription_id);

        // Old v4 / v5 from sub1 CANNOT cross over to sub2!
        foreach ([$v4, $v5] as $oldSubToken) {
            $this->postJson('/api/v1/subscriptions/license/verify', [
                'business_id' => 'BIZ-P62-B',
                'canonical_payload' => $oldSubToken->signed_payload,
                'signature_base64' => $oldSubToken->signature_base64,
            ])->assertStatus(403)->assertJsonPath('code', 'LICENSE_REVOKED');
        }

        // Cancellation blocks license refresh; natural expiry prevents expired token refresh.
        Sanctum::actingAs($admin);
        $this->postJson("/api/v1/superuser/businesses/BIZ-P62-B/subscriptions/{$sub2->id}/cancel", [
            'reason' => 'Cancelled by admin',
        ])->assertStatus(200);
        $this->assertSame(BusinessLicenseToken::STATE_INVALIDATED, $sub2Token->fresh()->lifecycleState());

        Sanctum::actingAs($ownerA);
        $this->postJson('/api/v1/subscriptions/license/verify', [
            'business_id' => 'BIZ-P62-B',
            'canonical_payload' => $sub2Token->signed_payload,
            'signature_base64' => $sub2Token->signature_base64,
        ])->assertStatus(403)->assertJsonPath('code', 'LICENSE_REVOKED');

        // Business with only UNUSED (queued) subscription cannot obtain active license prematurely.
        try {
            $licenses->issueForBusiness('BIZ-P62-B', 'OWNER', $ownerA->id, 'no-active', $t0->addHours(4));
            $this->fail('Expected SUBSCRIPTION_NOT_ELIGIBLE_FOR_LICENSE');
        } catch (SubscriptionException $e) {
            $this->assertSame('SUBSCRIPTION_NOT_ELIGIBLE_FOR_LICENSE', $e->errorCode);
        }
    }

    public function test_supersession_audit_failure_rolls_back_entire_issuance(): void
    {
        $t0 = CarbonImmutable::create(2026, 12, 10, 10, 0, 0, 'UTC');
        CarbonImmutable::setTestNow($t0);

        $owner = $this->createUser('P623-ROLLBACK-OWNER', 'OWNER');
        ['subscription' => $subscription] = $this->createSubscribedBusiness(
            'BIZ-P623-ROLLBACK',
            $owner->id,
            $t0,
        );

        $licenses = app(SubscriptionLicenseService::class);
        $oldToken = $licenses->issueForBusiness(
            'BIZ-P623-ROLLBACK',
            'OWNER',
            $owner->id,
            'p623-rollback-v1',
            $t0,
        );

        $oldTokenBefore = $oldToken->fresh();
        $subscriptionBefore = $subscription->fresh();
        $tokenCountBefore = BusinessLicenseToken::where('business_id', 'BIZ-P623-ROLLBACK')->count();
        $issuedAuditCountBefore = SubscriptionAuditLog::where('business_id', 'BIZ-P623-ROLLBACK')
            ->where('event_type', 'LICENSE_ISSUED')
            ->count();
        $supersededAuditCountBefore = SubscriptionAuditLog::where('business_id', 'BIZ-P623-ROLLBACK')
            ->where('event_type', 'LICENSE_SUPERSEDED')
            ->count();

        $failSupersededAudit = true;
        SubscriptionAuditLog::creating(function (SubscriptionAuditLog $audit) use (&$failSupersededAudit): void {
            if ($failSupersededAudit && $audit->event_type === 'LICENSE_SUPERSEDED') {
                throw new RuntimeException('Simulated LICENSE_SUPERSEDED audit persistence failure');
            }
        });

        try {
            $licenses->issueForBusiness(
                'BIZ-P623-ROLLBACK',
                'OWNER',
                $owner->id,
                'p623-rollback-v2',
                $t0->addMinutes(5),
            );
            $this->fail('Expected simulated supersession audit persistence failure.');
        } catch (RuntimeException $e) {
            $this->assertSame(
                'Simulated LICENSE_SUPERSEDED audit persistence failure',
                $e->getMessage(),
            );
        } finally {
            $failSupersededAudit = false;
        }

        $oldTokenAfter = $oldToken->fresh();
        $subscriptionAfter = $subscription->fresh();

        $this->assertSame(BusinessLicenseToken::STATE_ACTIVE, $oldTokenAfter->lifecycleState());
        $this->assertNull($oldTokenAfter->superseded_by_token_id);
        $this->assertNull($oldTokenAfter->revoked_at);
        $this->assertNull($oldTokenAfter->revocation_reason);
        $this->assertSame((string) $oldTokenBefore->id, (string) $oldTokenAfter->id);
        $this->assertSame((int) $oldTokenBefore->token_version, (int) $oldTokenAfter->token_version);

        $this->assertSame($tokenCountBefore, BusinessLicenseToken::where('business_id', 'BIZ-P623-ROLLBACK')->count());
        $this->assertSame(
            0,
            BusinessLicenseToken::where('business_id', 'BIZ-P623-ROLLBACK')
                ->where('token_version', '>', (int) $oldTokenBefore->token_version)
                ->count(),
        );

        $this->assertSame(
            $supersededAuditCountBefore,
            SubscriptionAuditLog::where('business_id', 'BIZ-P623-ROLLBACK')
                ->where('event_type', 'LICENSE_SUPERSEDED')
                ->count(),
        );
        $this->assertSame(
            $issuedAuditCountBefore,
            SubscriptionAuditLog::where('business_id', 'BIZ-P623-ROLLBACK')
                ->where('event_type', 'LICENSE_ISSUED')
                ->count(),
        );

        $this->assertSame((string) $subscriptionBefore->id, (string) $subscriptionAfter->id);
        $this->assertSame((string) $subscriptionBefore->status, (string) $subscriptionAfter->status);
        $this->assertSame(
            $subscriptionBefore->expires_at?->toIso8601String(),
            $subscriptionAfter->expires_at?->toIso8601String(),
        );
    }

    public function test_failed_issuance_creates_no_partial_supersession_transition(): void
    {
        $t0 = CarbonImmutable::create(2026, 12, 10, 10, 0, 0, 'UTC');
        $business = new Business;
        $business->forceFill([
            'id' => 'BIZ-P623-NO-SUB',
            'name' => 'No Active Subscription',
            'status' => 'ACTIVE',
            'is_deleted' => 0,
        ]);
        $business->save();

        try {
            app(SubscriptionLicenseService::class)
                ->issueForBusiness('BIZ-P623-NO-SUB', 'OWNER', 'P623-OWNER', 'p623-failed', $t0);
            $this->fail('Expected SUBSCRIPTION_NOT_ELIGIBLE_FOR_LICENSE');
        } catch (SubscriptionException $e) {
            $this->assertSame('SUBSCRIPTION_NOT_ELIGIBLE_FOR_LICENSE', $e->errorCode);
        }

        $this->assertSame(0, BusinessLicenseToken::where('business_id', 'BIZ-P623-NO-SUB')->count());
        $this->assertSame(
            0,
            SubscriptionAuditLog::where('business_id', 'BIZ-P623-NO-SUB')
                ->where('event_type', 'LICENSE_SUPERSEDED')
                ->count(),
        );
    }

    public function test_future_supersession_audit_is_atomic_linked_and_idempotent(): void
    {
        $t0 = CarbonImmutable::create(2026, 12, 10, 10, 0, 0, 'UTC');
        CarbonImmutable::setTestNow($t0);

        $owner = $this->createUser('P623-OWNER', 'OWNER');
        $admin = $this->createUser('P623-ADMIN', 'SUPER_ADMIN');
        $this->createSubscribedBusiness('BIZ-P623-A', $owner->id, $t0);

        $licenses = app(SubscriptionLicenseService::class);
        $v1 = $licenses->issueForBusiness('BIZ-P623-A', 'OWNER', $owner->id, 'p623-v1', $t0);
        $v2 = $licenses->issueForBusiness('BIZ-P623-A', 'OWNER', $owner->id, 'p623-v2', $t0->addMinutes(5));

        $audit = SubscriptionAuditLog::where('business_id', 'BIZ-P623-A')
            ->where('event_type', 'LICENSE_SUPERSEDED')
            ->firstOrFail();

        $this->assertSame('LICENSE_SUPERSEDED', $audit->event_type);
        $this->assertSame((string) $v1->id, $audit->previous_state['old_license_id']);
        $this->assertSame(1, $audit->previous_state['old_token_version']);
        $this->assertSame(BusinessLicenseToken::STATE_SUPERSEDED, $audit->previous_state['lifecycle_state']);
        $this->assertSame((string) $v2->id, $audit->new_state['replacement_license_id']);
        $this->assertSame(2, $audit->new_state['replacement_token_version']);
        $this->assertSame(BusinessLicenseToken::STATE_ACTIVE, $audit->new_state['lifecycle_state']);

        $v2Replay = $licenses->issueForBusiness('BIZ-P623-A', 'OWNER', $owner->id, 'p623-v2', $t0->addMinutes(6));
        $this->assertSame((string) $v2->id, (string) $v2Replay->id);
        $this->assertSame(
            1,
            SubscriptionAuditLog::where('business_id', 'BIZ-P623-A')
                ->where('event_type', 'LICENSE_SUPERSEDED')
                ->count(),
        );

        Sanctum::actingAs($owner);
        $refreshV1 = $this->postJson('/api/v1/subscriptions/license/verify', [
            'business_id' => 'BIZ-P623-A',
            'canonical_payload' => $v1->signed_payload,
            'signature_base64' => $v1->signature_base64,
        ]);
        $refreshV1->assertStatus(200);
        $this->assertSame((string) $v2->id, $refreshV1->json('data.license.license_id'));

        $licenses->revokeLicense(
            'BIZ-P623-A',
            (string) $v1->id,
            'SUPERUSER',
            $admin->id,
            'Compromised superseded terminal',
            $t0->addMinutes(10),
        );

        $this->assertSame(BusinessLicenseToken::STATE_REVOKED, $v1->fresh()->lifecycleState());
        $this->assertNull($v1->fresh()->superseded_by_token_id);

        $this->postJson('/api/v1/subscriptions/license/verify', [
            'business_id' => 'BIZ-P623-A',
            'canonical_payload' => $v1->signed_payload,
            'signature_base64' => $v1->signature_base64,
        ])->assertStatus(403)->assertJsonPath('code', 'LICENSE_REVOKED');
    }

    public function test_review_c_signing_key_rotation_retirement_and_revocation_isolation(): void
    {
        $t0 = CarbonImmutable::create(2026, 12, 10, 10, 0, 0, 'UTC');
        CarbonImmutable::setTestNow($t0);

        $admin = $this->createUser('P62-SA-C', 'SUPER_ADMIN');
        $ownerA = $this->createUser('P62-OWN-CA', 'OWNER');
        $ownerB = $this->createUser('P62-OWN-CB', 'OWNER');

        $this->createSubscribedBusiness('BIZ-P62-CA', $ownerA->id, $t0);
        $this->createSubscribedBusiness('BIZ-P62-CB', $ownerB->id, $t0);

        /** @var SubscriptionLicenseService $licenses */
        $licenses = app(SubscriptionLicenseService::class);
        /** @var SubscriptionLicenseVerifier $verifier */
        $verifier = app(SubscriptionLicenseVerifier::class);
        /** @var Ed25519KeyManager $keyManager */
        $keyManager = app(Ed25519KeyManager::class);

        $tokA1 = $licenses->issueForBusiness('BIZ-P62-CA', 'OWNER', $ownerA->id, 'ca-1', $t0);
        $tokB1 = $licenses->issueForBusiness('BIZ-P62-CB', 'OWNER', $ownerB->id, 'cb-1', $t0);
        $tokA1Sup = $tokA1;
        $tokA2OnK1 = $licenses->issueForBusiness('BIZ-P62-CA', 'OWNER', $ownerA->id, 'ca-2', $t0->addMinutes(5));
        $tokARevokedOnK1 = $licenses->issueForBusiness('BIZ-P62-CA', 'OWNER', $ownerA->id, 'ca-rev', $t0->addMinutes(6));
        $licenses->revokeLicense('BIZ-P62-CA', (string) $tokARevokedOnK1->id, 'SUPERUSER', $admin->id, 'Revoked before rotation', $t0->addMinutes(7));
        $tokA4OnK1 = $licenses->issueForBusiness('BIZ-P62-CA', 'OWNER', $ownerA->id, 'ca-4', $t0->addMinutes(8));

        // Rotate active signing key from key1 -> key2; key1 becomes RETIRED (NOT revoked).
        $keyManager->rotateActiveKey($this->key2Id, $this->pub2B64, $t0->addMinutes(15), $admin->id, 'Scheduled 90d rotation');
        config([
            'subscription.signing.active_key_id' => $this->key2Id,
            'subscription.signing.active_private_key' => $this->sec2B64,
        ]);

        // Documented policy: RETIRED key1 retains verifiable historical tokens (does NOT break BIZ-P62-CB).
        $this->assertSame(LicenseSigningKey::STATUS_RETIRED, LicenseSigningKey::where('key_id', $this->key1Id)->value('status'));
        $verifyB1 = $verifier->verify($tokB1->signed_payload, $tokB1->signature_base64, $t0->addMinutes(20));
        $this->assertTrue($verifyB1['valid']);

        // Refreshing superseded tokA1 (signed by RETIRED key1) detects key rotation on tokA4OnK1
        // and cleanly issues a fresh active token signed by ACTIVE key2!
        Sanctum::actingAs($ownerA);
        $refreshedToK2 = $this->postJson('/api/v1/subscriptions/license/verify', [
            'business_id' => 'BIZ-P62-CA',
            'canonical_payload' => $tokA1Sup->signed_payload,
            'signature_base64' => $tokA1Sup->signature_base64,
        ])->assertStatus(200);
        $this->assertSame($this->key2Id, $refreshedToK2->json('data.license.signing_key_id'));
        $this->assertSame(5, $refreshedToK2->json('data.license.token_version'));

        // Retiring key1 MUST NOT make explicitly revoked tokARevokedOnK1 refreshable!
        $this->postJson('/api/v1/subscriptions/license/verify', [
            'business_id' => 'BIZ-P62-CA',
            'canonical_payload' => $tokARevokedOnK1->signed_payload,
            'signature_base64' => $tokARevokedOnK1->signature_base64,
        ])->assertStatus(403)->assertJsonPath('code', 'LICENSE_REVOKED');

        // Revoking key1 records revoked_at + reason on DB and blocks tokB1 immediately,
        // while leaving BIZ-P62-CA's key2-signed v5 unaffected & never leaking private keys.
        Sanctum::actingAs($admin);
        $revokeKeyRes = $this->postJson("/api/v1/superuser/signing-keys/{$this->key1Id}/revoke", [
            'reason' => 'Suspected key1 exposure',
        ])->assertStatus(200);
        $this->assertSame(LicenseSigningKey::STATUS_REVOKED, $revokeKeyRes->json('data.signing_key.status'));
        $this->assertNotNull($revokeKeyRes->json('data.signing_key.revoked_at'));
        $this->assertSame('Suspected key1 exposure', $revokeKeyRes->json('data.signing_key.revocation_reason'));

        $keysIndexContent = $this->getJson('/api/v1/superuser/signing-keys')->assertStatus(200)->getContent();
        $this->assertStringNotContainsString($this->sec1B64, $keysIndexContent);
        $this->assertStringNotContainsString($this->sec2B64, $keysIndexContent);

        Sanctum::actingAs($ownerB);
        $this->postJson('/api/v1/subscriptions/license/verify', [
            'business_id' => 'BIZ-P62-CB',
            'canonical_payload' => $tokB1->signed_payload,
            'signature_base64' => $tokB1->signature_base64,
        ])->assertStatus(403)->assertJsonPath('code', 'SIGNING_KEY_REVOKED');

        Sanctum::actingAs($ownerA);
        $this->postJson('/api/v1/subscriptions/license/verify', [
            'business_id' => 'BIZ-P62-CA',
            'canonical_payload' => $refreshedToK2->json('data.license.canonical_payload'),
            'signature_base64' => $refreshedToK2->json('data.license.signature_base64'),
        ])->assertStatus(200)->assertJsonPath('data.license.signing_key_id', $this->key2Id);
    }
}
