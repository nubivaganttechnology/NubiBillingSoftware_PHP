<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\BusinessLicenseToken;
use App\Models\BusinessSubscription;
use App\Models\Plan;
use App\Models\PlanFeature;
use App\Models\PlanLimit;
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
use Tests\TestCase;

class Phase61LicenseRefreshAndPlanValidationTest extends TestCase
{
    private string $keyId = 'p61-key-1';

    private string $publicKeyBase64 = '';

    private string $privateKeyBase64 = '';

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

        $kp = sodium_crypto_sign_keypair();
        $this->privateKeyBase64 = base64_encode(sodium_crypto_sign_secretkey($kp));
        $this->publicKeyBase64 = base64_encode(sodium_crypto_sign_publickey($kp));
        sodium_memzero($kp);

        config([
            'subscription.signing.active_key_id' => $this->keyId,
            'subscription.signing.active_private_key' => $this->privateKeyBase64,
            'subscription.signing.private_keys' => json_encode([$this->keyId => $this->privateKeyBase64], JSON_THROW_ON_ERROR),
        ]);

        app(Ed25519KeyManager::class)->registerPublicKey($this->keyId, $this->publicKeyBase64, true, null, 'TEST_SETUP', 'Phase 6.1 init');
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

    private function createUser(string $id, string $role = 'OWNER', string $status = 'ACTIVE'): User
    {
        $user = new User;
        $user->forceFill([
            'id' => $id,
            'name' => $id,
            'email' => "{$id}@example.com",
            'password' => bcrypt('Secret#123'),
            'role' => $role,
            'status' => $status,
            'is_active' => $status === 'ACTIVE',
        ]);
        $user->save();

        return $user;
    }

    private function createSubscribedBusiness(string $bizId, string $ownerId, CarbonImmutable $nowUtc): BusinessSubscription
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
            'code' => 'P61_PLAN_'.Str::upper(substr($bizId, 0, 8)),
            'name' => 'Phase 6.1 Starter',
            'visibility' => Plan::VISIBILITY_PUBLIC,
            'price_paise' => 99900,
            'currency' => 'INR',
            'duration_seconds' => 2592000,
            'plan_version' => 1,
            'is_active' => true,
        ]);
        PlanFeature::create(['plan_id' => $plan->id, 'feature_key' => 'pos.basic', 'is_enabled' => true]);
        PlanLimit::create(['plan_id' => $plan->id, 'limit_key' => 'max_outlets', 'limit_value' => 2, 'limit_period' => 'LIFETIME']);

        /** @var SubscriptionPurchaseService $purchases */
        $purchases = app(SubscriptionPurchaseService::class);
        $res = $purchases->purchasePublicPlan($bizId, (int) $plan->id, 'OWNER', $ownerId, 'pay_'.$bizId, 'RAZORPAY', 'idem_'.$bizId, $nowUtc);

        return $res['subscription'];
    }

    public function test_superseded_authentic_token_refreshes_cleanly_while_revoked_and_invalid_tokens_fail_closed(): void
    {
        $t0 = CarbonImmutable::create(2026, 12, 10, 10, 0, 0, 'UTC');
        CarbonImmutable::setTestNow($t0);

        $admin = $this->createUser('SA-1', 'SUPER_ADMIN');
        $ownerA = $this->createUser('OWN-A', 'OWNER');
        $ownerB = $this->createUser('OWN-B', 'OWNER');

        $subA = $this->createSubscribedBusiness('BIZ-A', $ownerA->id, $t0);
        $this->createSubscribedBusiness('BIZ-B', $ownerB->id, $t0);

        /** @var SubscriptionLicenseService $licenses */
        $licenses = app(SubscriptionLicenseService::class);
        /** @var SubscriptionLicenseVerifier $verifier */
        $verifier = app(SubscriptionLicenseVerifier::class);

        // 1. Terminal A obtains v1; Terminal B issues v2 (superseding v1)
        Sanctum::actingAs($ownerA);
        $resV1 = $this->postJson('/api/v1/subscriptions/license/verify', [
            'business_id' => 'BIZ-A',
            'idempotency_key' => 'term-a-v1',
        ])->assertStatus(200);
        $v1Id = (string) $resV1->json('data.license.license_id');
        $v1Payload = (string) $resV1->json('data.license.canonical_payload');
        $v1Sig = (string) $resV1->json('data.license.signature_base64');
        $v1ExpiresAt = (string) $resV1->json('data.license.expires_at');

        CarbonImmutable::setTestNow($t0->addMinutes(5));
        $v2Token = $licenses->issueForBusiness('BIZ-A', 'OWNER', $ownerA->id, 'term-b-v2', $t0->addMinutes(5));
        $this->assertSame(2, (int) $v2Token->token_version);
        $this->assertTrue((bool) BusinessLicenseToken::find($v1Id)?->isRevoked());

        // Standalone verifier MUST still reject superseded v1
        $standaloneCheck = $verifier->verify($v1Payload, $v1Sig, $t0->addMinutes(6));
        $this->assertFalse($standaloneCheck['valid']);
        $this->assertSame('LICENSE_REVOKED', $standaloneCheck['error_code']);

        // 2. Terminal A presents authentic superseded v1 (including reusing its old idempotency_key) -> receives current v2 idempotently!
        $refreshFromV1 = $this->postJson('/api/v1/subscriptions/license/verify', [
            'business_id' => 'BIZ-A',
            'canonical_payload' => $v1Payload,
            'signature_base64' => $v1Sig,
            'idempotency_key' => 'term-a-v1',
        ])->assertStatus(200);
        $this->assertSame((string) $v2Token->id, $refreshFromV1->json('data.license.license_id'));
        $this->assertSame(2, $refreshFromV1->json('data.license.token_version'));
        // Expiry never extends during refresh
        $this->assertSame($v1ExpiresAt, $refreshFromV1->json('data.license.expires_at'));

        // Concurrent/repeated v1 refresh remains idempotent and does not churn versions
        $refreshRepeat = $this->postJson('/api/v1/subscriptions/license/verify', [
            'business_id' => 'BIZ-A',
            'canonical_payload' => $v1Payload,
            'signature_base64' => $v1Sig,
        ])->assertStatus(200);
        $this->assertSame((string) $v2Token->id, $refreshRepeat->json('data.license.license_id'));
        $this->assertSame(2, (int) BusinessLicenseToken::where('business_id', 'BIZ-A')->max('token_version'));

        // 3. Authentic current token refresh (v2 -> v3) issues fresh TTL capped at expires_at
        CarbonImmutable::setTestNow($t0->addHours(10));
        $resV3 = $this->postJson('/api/v1/subscriptions/license/verify', [
            'business_id' => 'BIZ-A',
            'canonical_payload' => (string) $refreshFromV1->json('data.license.canonical_payload'),
            'signature_base64' => (string) $refreshFromV1->json('data.license.signature_base64'),
        ])->assertStatus(200);
        $v3Id = (string) $resV3->json('data.license.license_id');
        $v3Payload = (string) $resV3->json('data.license.canonical_payload');
        $v3Sig = (string) $resV3->json('data.license.signature_base64');
        $this->assertSame(3, $resV3->json('data.license.token_version'));
        $this->assertSame($v1ExpiresAt, $resV3->json('data.license.expires_at'));

        // 4. Key rotation or entitlement change causes outdated v1 refresh to issue fresh authoritative v4
        Sanctum::actingAs($admin);
        $this->putJson('/api/v1/superuser/businesses/BIZ-A/feature-overrides', [
            'overrides' => [
                ['feature_key' => 'gst.einvoice', 'is_enabled' => true, 'reason' => 'Override test'],
            ],
        ])->assertStatus(200);

        Sanctum::actingAs($ownerA);
        CarbonImmutable::setTestNow($t0->addHours(11));
        $refreshAfterOverride = $this->postJson('/api/v1/subscriptions/license/verify', [
            'business_id' => 'BIZ-A',
            'canonical_payload' => $v1Payload,
            'signature_base64' => $v1Sig,
        ])->assertStatus(200);
        $this->assertSame(4, $refreshAfterOverride->json('data.license.token_version'));
        $v4Payload = (string) $refreshAfterOverride->json('data.license.canonical_payload');
        $v4Sig = (string) $refreshAfterOverride->json('data.license.signature_base64');
        $v4Id = (string) $refreshAfterOverride->json('data.license.license_id');

        // 5. Wrong-business token rejected cleanly without leaking target state
        $resBizB = $this->actingAs($ownerB)->postJson('/api/v1/subscriptions/license/verify', [
            'business_id' => 'BIZ-B',
        ])->assertStatus(200);
        $this->actingAs($ownerA)->postJson('/api/v1/subscriptions/license/verify', [
            'business_id' => 'BIZ-A',
            'canonical_payload' => (string) $resBizB->json('data.license.canonical_payload'),
            'signature_base64' => (string) $resBizB->json('data.license.signature_base64'),
        ])->assertStatus(403)->assertJsonPath('code', 'CROSS_BUSINESS_LICENSE_REJECTED');

        // 6. Tampered signature / payload rejected
        $this->actingAs($ownerA)->postJson('/api/v1/subscriptions/license/verify', [
            'business_id' => 'BIZ-A',
            'canonical_payload' => str_replace('"token_version":4', '"token_version":9', $v4Payload),
            'signature_base64' => $v4Sig,
        ])->assertStatus(403)->assertJsonPath('code', 'INVALID_SIGNATURE');

        $this->actingAs($ownerA)->postJson('/api/v1/subscriptions/license/verify', [
            'business_id' => 'BIZ-A',
            'canonical_payload' => $v4Payload,
            'signature_base64' => base64_encode(random_bytes(64)),
        ])->assertStatus(403)->assertJsonPath('code', 'INVALID_SIGNATURE');

        // 7. DB sequence/replay tamper (clearing revoked_at on older v3 while v4 exists) rejected
        DB::table('business_license_tokens')->where('id', $v3Id)->update(['revoked_at' => null]);
        $this->actingAs($ownerA)->postJson('/api/v1/subscriptions/license/verify', [
            'business_id' => 'BIZ-A',
            'canonical_payload' => $v3Payload,
            'signature_base64' => $v3Sig,
        ])->assertStatus(403)->assertJsonPath('code', 'TOKEN_VERSION_SUPERSEDED');
        DB::table('business_license_tokens')->where('id', $v3Id)->update(['revoked_at' => $t0->addHours(11)]);

        // 8. Explicitly revoked outdated token (e.g. compromised device v3 revoked BEFORE v4) remains rejected even when v4 is active!
        $v3Fresh = $licenses->issueForBusiness('BIZ-A', 'OWNER', $ownerA->id, 'dev-rev-test', $t0->addHours(12));
        $licenses->revokeLicense('BIZ-A', (string) $v3Fresh->id, 'SUPERUSER', $admin->id, 'Compromised terminal', $t0->addHours(13));
        $v6Valid = $licenses->issueForBusiness('BIZ-A', 'OWNER', $ownerA->id, 'dev-good-test', $t0->addHours(14));
        $this->actingAs($ownerA)->postJson('/api/v1/subscriptions/license/verify', [
            'business_id' => 'BIZ-A',
            'canonical_payload' => $v3Fresh->signed_payload,
            'signature_base64' => $v3Fresh->signature_base64,
        ])->assertStatus(403)->assertJsonPath('code', 'LICENSE_REVOKED');

        // 9. Explicit revocation of latest license blocks BOTH current token and older superseded v1
        $licenses->revokeLicense('BIZ-A', (string) $v6Valid->id, 'SUPERUSER', $admin->id, 'Hold account', $t0->addHours(15));
        $this->actingAs($ownerA)->postJson('/api/v1/subscriptions/license/verify', [
            'business_id' => 'BIZ-A',
            'canonical_payload' => $v6Valid->signed_payload,
            'signature_base64' => $v6Valid->signature_base64,
        ])->assertStatus(403)->assertJsonPath('code', 'LICENSE_REVOKED');
        $this->actingAs($ownerA)->postJson('/api/v1/subscriptions/license/verify', [
            'business_id' => 'BIZ-A',
            'canonical_payload' => $v1Payload,
            'signature_base64' => $v1Sig,
        ])->assertStatus(403)->assertJsonPath('code', 'LICENSE_REVOKED');

        // 10. Inactive/revoked user rejected
        $inactiveOwner = $this->createUser('OWN-INACT', 'OWNER', 'INACTIVE');
        $this->actingAs($inactiveOwner)->postJson('/api/v1/subscriptions/license/verify', [
            'business_id' => 'BIZ-A',
            'canonical_payload' => $v1Payload,
            'signature_base64' => $v1Sig,
        ])->assertStatus(403);

        // Re-issue v7, test suspension & expiration block refresh cleanly
        $v7Valid = $licenses->issueForBusiness('BIZ-A', 'OWNER', $ownerA->id, 'reissue-7', $t0->addHours(16));
        Sanctum::actingAs($admin);
        $this->postJson('/api/v1/superuser/businesses/BIZ-A/subscriptions/suspend', ['reason' => 'Suspended'])
            ->assertStatus(200);
        $this->actingAs($ownerA)->postJson('/api/v1/subscriptions/license/verify', [
            'business_id' => 'BIZ-A',
            'canonical_payload' => $v7Valid->signed_payload,
            'signature_base64' => $v7Valid->signature_base64,
        ])->assertStatus(403);

        Sanctum::actingAs($admin);
        $this->postJson('/api/v1/superuser/businesses/BIZ-A/subscriptions/restore', ['reason' => 'Restored'])
            ->assertStatus(200);
        $v8Valid = $licenses->issueForBusiness('BIZ-A', 'OWNER', $ownerA->id, 'reissue-8', $t0->addHours(17));

        // 11. Expired subscription cannot be reactivated by refresh
        $subA->refresh();
        CarbonImmutable::setTestNow(CarbonImmutable::instance($subA->expires_at)->addSecond());
        $this->actingAs($ownerA)->postJson('/api/v1/subscriptions/license/verify', [
            'business_id' => 'BIZ-A',
            'canonical_payload' => $v8Valid->signed_payload,
            'signature_base64' => $v8Valid->signature_base64,
        ])->assertStatus(403)->assertJsonPath('code', 'LICENSE_EXPIRED');

        // 12. Unknown & revoked signing key rejected cleanly
        CarbonImmutable::setTestNow($t0->addHours(18));
        $unknownPayload = str_replace($this->keyId, 'unknown-key-999', $v4Payload);
        $this->actingAs($ownerA)->postJson('/api/v1/subscriptions/license/verify', [
            'business_id' => 'BIZ-A',
            'canonical_payload' => $unknownPayload,
            'signature_base64' => $v4Sig,
        ])->assertStatus(403)->assertJsonPath('code', 'SIGNING_KEY_NOT_FOUND');

        $kp2 = sodium_crypto_sign_keypair();
        $pub2 = base64_encode(sodium_crypto_sign_publickey($kp2));
        $sec2 = base64_encode(sodium_crypto_sign_secretkey($kp2));
        sodium_memzero($kp2);
        app(Ed25519KeyManager::class)->rotateActiveKey('p61-key-2', $pub2, $t0->addHours(18), $admin->id, 'Rotate');
        config([
            'subscription.signing.active_key_id' => 'p61-key-2',
            'subscription.signing.active_private_key' => $sec2,
            'subscription.signing.private_keys' => json_encode([
                $this->keyId => $this->privateKeyBase64,
                'p61-key-2' => $sec2,
            ], JSON_THROW_ON_ERROR),
        ]);
        app(Ed25519KeyManager::class)->revokeKey($this->keyId, $t0->addHours(19), $admin->id, 'Key compromised');
        $this->actingAs($ownerA)->postJson('/api/v1/subscriptions/license/verify', [
            'business_id' => 'BIZ-A',
            'canonical_payload' => $v4Payload,
            'signature_base64' => $v4Sig,
        ])->assertStatus(403)->assertJsonPath('code', 'SIGNING_KEY_REVOKED');
    }

    public function test_public_and_private_plan_limits_validation_returns_structured_422_and_never_500(): void
    {
        $admin = $this->createUser('SA-PLAN', 'SUPER_ADMIN');
        $owner = $this->createUser('OWN-PLAN', 'OWNER');
        $this->createSubscribedBusiness('BIZ-P', $owner->id, CarbonImmutable::now('UTC'));

        Sanctum::actingAs($admin);

        // 1. Omitted optional limits & empty limits allowed cleanly on BOTH public and private plans
        $pubOmitted = $this->postJson('/api/v1/superuser/plans', [
            'code' => 'P61_PUB_OMIT',
            'name' => 'Public Omitted Limits',
            'price_paise' => 10000,
            'duration_seconds' => 2592000,
            'features' => ['pos.basic' => true],
        ])->assertStatus(201);
        $this->assertSame([], $pubOmitted->json('data.limits'));

        $pubEmpty = $this->postJson('/api/v1/superuser/plans', [
            'code' => 'P61_PUB_EMPTY',
            'name' => 'Public Empty Limits',
            'price_paise' => 10000,
            'duration_seconds' => 2592000,
            'features' => ['pos.basic' => true],
            'limits' => [],
        ])->assertStatus(201);
        $this->assertSame([], $pubEmpty->json('data.limits'));

        $privOmitted = $this->postJson('/api/v1/superuser/plans/private', [
            'target_business_id' => 'BIZ-P',
            'code' => 'P61_PRIV_OMIT',
            'name' => 'Private Omitted Limits',
            'price_paise' => 20000,
            'duration_seconds' => 2592000,
            'features' => ['pos.basic' => true],
        ])->assertStatus(201);
        $this->assertSame([], $privOmitted->json('data.plan.limits'));

        $privEmpty = $this->postJson('/api/v1/superuser/plans/private', [
            'target_business_id' => 'BIZ-P',
            'code' => 'P61_PRIV_EMPTY',
            'name' => 'Private Empty Limits',
            'price_paise' => 20000,
            'duration_seconds' => 2592000,
            'features' => ['pos.basic' => true],
            'limits' => [],
        ])->assertStatus(201);
        $this->assertSame([], $privEmpty->json('data.plan.limits'));

        // 2. Valid complete limits (all supported periods & null unlimited value)
        $pubComplete = $this->postJson('/api/v1/superuser/plans', [
            'code' => 'P61_PUB_FULL',
            'name' => 'Public Complete Limits',
            'price_paise' => 49900,
            'duration_seconds' => 2592000,
            'features' => ['pos.basic' => true],
            'limits' => [
                'max_outlets' => ['value' => 3, 'period' => 'LIFETIME'],
                'max_monthly_bills' => ['value' => 5000, 'period' => 'MONTHLY'],
                'max_daily_exports' => ['value' => 10, 'period' => 'daily'],
                'max_products' => ['value' => null, 'period' => 'TOTAL'],
            ],
        ])->assertStatus(201);
        $pubId = (int) $pubComplete->json('data.id');
        $this->assertSame(3, $pubComplete->json('data.limits.max_outlets.value'));
        $this->assertSame('DAILY', $pubComplete->json('data.limits.max_daily_exports.period'));

        // Update preserving omitted limits
        $this->putJson("/api/v1/superuser/plans/{$pubId}", ['name' => 'Public Updated Only'])
            ->assertStatus(200)
            ->assertJsonPath('data.limits.max_outlets.value', 3);

        // 3. Invalid nested limit payloads MUST return 422 (never 500) on BOTH public and private create + public update
        $malformedCases = [
            'missing_value' => [
                'limits' => ['max_outlets' => ['period' => 'LIFETIME']],
                'errorKey' => 'errors.limits.max_outlets.value',
            ],
            'missing_period' => [
                'limits' => ['max_outlets' => ['value' => 5]],
                'errorKey' => 'errors.limits.max_outlets.period',
            ],
            'unexpected_keys_phase6_bug' => [
                'limits' => ['max_invoices' => ['limit_value' => 100, 'limit_period' => 'MONTHLY']],
                'errorKey' => 'errors.limits.max_invoices',
            ],
            'invalid_nested_scalar' => [
                'limits' => ['max_outlets' => 5],
                'errorKey' => 'errors.limits.max_outlets',
            ],
            'invalid_list_limits' => [
                'limits' => [['value' => 5, 'period' => 'LIFETIME']],
                'errorKey' => 'errors.limits',
            ],
            'invalid_period_enum' => [
                'limits' => ['max_outlets' => ['value' => 5, 'period' => 'YEARLY']],
                'errorKey' => 'errors.limits.max_outlets.period',
            ],
            'empty_period_string' => [
                'limits' => ['max_outlets' => ['value' => 5, 'period' => '']],
                'errorKey' => 'errors.limits.max_outlets.period',
            ],
            'negative_value' => [
                'limits' => ['max_outlets' => ['value' => -1, 'period' => 'LIFETIME']],
                'errorKey' => 'errors.limits.max_outlets.value',
            ],
            'non_integer_string_value' => [
                'limits' => ['max_outlets' => ['value' => 'five', 'period' => 'LIFETIME']],
                'errorKey' => 'errors.limits.max_outlets.value',
            ],
            'float_value' => [
                'limits' => ['max_outlets' => ['value' => 2.5, 'period' => 'LIFETIME']],
                'errorKey' => 'errors.limits.max_outlets.value',
            ],
            'bool_value' => [
                'limits' => ['max_outlets' => ['value' => true, 'period' => 'LIFETIME']],
                'errorKey' => 'errors.limits.max_outlets.value',
            ],
        ];

        $idx = 0;
        foreach ($malformedCases as $caseName => $case) {
            $idx++;
            $expectedKey = substr($case['errorKey'], strlen('errors.'));
            $pubBad = $this->postJson('/api/v1/superuser/plans', [
                'code' => "P61_BAD_PUB_{$idx}",
                'name' => "Bad Pub {$caseName}",
                'price_paise' => 10000,
                'duration_seconds' => 2592000,
                'features' => ['pos.basic' => true],
                'limits' => $case['limits'],
            ]);
            $pubBad->assertStatus(422, "Public create {$caseName} expected 422, got {$pubBad->getStatusCode()}");
            $this->assertArrayHasKey($expectedKey, (array) $pubBad->json('errors'), "Public create {$caseName} missing {$case['errorKey']}");

            $privBad = $this->postJson('/api/v1/superuser/plans/private', [
                'target_business_id' => 'BIZ-P',
                'code' => "P61_BAD_PRIV_{$idx}",
                'name' => "Bad Priv {$caseName}",
                'price_paise' => 10000,
                'duration_seconds' => 2592000,
                'features' => ['pos.basic' => true],
                'limits' => $case['limits'],
            ]);
            $privBad->assertStatus(422, "Private create {$caseName} expected 422, got {$privBad->getStatusCode()}");
            $this->assertArrayHasKey($expectedKey, (array) $privBad->json('errors'), "Private create {$caseName} missing {$case['errorKey']}");

            $updBad = $this->putJson("/api/v1/superuser/plans/{$pubId}", [
                'limits' => $case['limits'],
            ]);
            $updBad->assertStatus(422, "Public update {$caseName} expected 422, got {$updBad->getStatusCode()}");
            $this->assertArrayHasKey($expectedKey, (array) $updBad->json('errors'), "Public update {$caseName} missing {$case['errorKey']}");
        }
    }
}
