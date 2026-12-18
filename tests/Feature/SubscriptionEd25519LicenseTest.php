<?php

namespace Tests\Feature;

use App\Exceptions\SubscriptionException;
use App\Models\AuditLog;
use App\Models\Business;
use App\Models\BusinessLicenseToken;
use App\Models\LicenseSigningKey;
use App\Models\Plan;
use App\Models\PlanFeature;
use App\Models\PlanLimit;
use App\Models\SubscriptionAuditLog;
use App\Models\SubscriptionPayment;
use App\Services\Subscription\Ed25519KeyManager;
use App\Services\Subscription\LicensePayloadCanonicalizer;
use App\Services\Subscription\SubscriptionLicenseService;
use App\Services\Subscription\SubscriptionLicenseVerifier;
use App\Services\Subscription\SubscriptionPurchaseService;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;

class SubscriptionEd25519LicenseTest extends TestCase
{
    private Ed25519KeyManager $keyManager;

    private SubscriptionLicenseService $licenses;

    private SubscriptionLicenseVerifier $verifier;

    private SubscriptionPurchaseService $purchases;

    private LicensePayloadCanonicalizer $canonicalizer;

    protected function setUp(): void
    {
        parent::setUp();

        $businessesMigration = require database_path('migrations/2026_10_31_000000_create_returns_and_credit_notes_system_tables.php');
        $businessesMigration->up();

        (require database_path('migrations/2026_12_10_000001_create_subscription_plans_tables.php'))->up();
        (require database_path('migrations/2026_12_10_000002_create_business_subscriptions_and_snapshots_tables.php'))->up();
        (require database_path('migrations/2026_12_10_000003_create_subscription_overrides_payments_audit_and_licenses_tables.php'))->up();
        (require database_path('migrations/2026_12_10_000004_add_signing_active_slot_and_license_idempotency.php'))->up();
        (require database_path('migrations/2026_12_10_000006_add_lifecycle_state_to_business_license_tokens.php'))->up();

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

        Schema::create('app_remote_feature_flags', function (Blueprint $table): void {
            $table->id();
            $table->string('feature_key')->unique();
            $table->string('feature_name');
            $table->string('category')->default('MODULE');
            $table->boolean('is_enabled')->default(true);
            $table->string('target_business_id')->nullable();
            $table->string('target_platform')->nullable();
            $table->string('min_app_version')->nullable();
            $table->string('disabled_reason')->nullable();
            $table->string('updated_by')->nullable();
            $table->timestamps();
        });

        $this->keyManager = app(Ed25519KeyManager::class);
        $this->licenses = app(SubscriptionLicenseService::class);
        $this->verifier = app(SubscriptionLicenseVerifier::class);
        $this->purchases = app(SubscriptionPurchaseService::class);
        $this->canonicalizer = app(LicensePayloadCanonicalizer::class);
    }

    /**
     * @return array{key_id: string, public_b64: string, secret_b64: string}
     */
    private function generateAndRegisterKey(string $keyId = 'ed25519-k1', bool $configureActive = true): array
    {
        $pair = sodium_crypto_sign_keypair();
        $pubB64 = base64_encode(sodium_crypto_sign_publickey($pair));
        $secB64 = base64_encode(sodium_crypto_sign_secretkey($pair));
        sodium_memzero($pair);

        $this->keyManager->registerPublicKey($keyId, $pubB64, true);

        if ($configureActive) {
            config([
                'subscription.signing.active_key_id' => $keyId,
                'subscription.signing.active_private_key' => $secB64,
            ]);
        }

        return [
            'key_id' => $keyId,
            'public_b64' => $pubB64,
            'secret_b64' => $secB64,
        ];
    }

    private function createBusiness(string $id): Business
    {
        $business = new Business;
        $business->forceFill([
            'id' => $id,
            'name' => 'License Biz '.$id,
            'status' => 'ACTIVE',
            'is_deleted' => false,
            'payload' => ['businessId' => $id],
        ]);
        $business->save();

        return $business;
    }

    private function createActiveSubscribedBusiness(
        string $businessId,
        CarbonImmutable $startAtUtc,
        int $durationSeconds = 2592000,
    ): array {
        $biz = $this->createBusiness($businessId);
        $plan = Plan::create([
            'code' => 'pro_'.$businessId,
            'name' => 'Pro Business',
            'visibility' => Plan::VISIBILITY_PUBLIC,
            'price_paise' => 39900,
            'currency' => 'INR',
            'duration_seconds' => $durationSeconds,
            'plan_version' => 1,
            'is_active' => true,
        ]);
        PlanFeature::create(['plan_id' => $plan->id, 'feature_key' => 'pos.basic', 'is_enabled' => true]);
        PlanFeature::create(['plan_id' => $plan->id, 'feature_key' => 'hr.attendance_face', 'is_enabled' => true]);
        PlanLimit::create([
            'plan_id' => $plan->id,
            'limit_key' => 'max_outlets',
            'limit_value' => 3,
            'limit_period' => PlanLimit::PERIOD_TOTAL,
        ]);

        $res = $this->purchases->purchasePublicPlan(
            $biz->id,
            $plan->id,
            'OWNER',
            'owner-1',
            'ptm-'.$businessId,
            SubscriptionPayment::GATEWAY_PAYTM,
            'idem-'.$businessId,
            $startAtUtc
        );

        return ['business' => $biz, 'plan' => $plan, 'subscription' => $res['subscription']];
    }

    public function test_valid_license_issuance_canonical_payload_and_verification(): void
    {
        $t0 = CarbonImmutable::create(2026, 6, 1, 10, 0, 0, 'UTC');
        $key = $this->generateAndRegisterKey('ed25519-main-1');
        $setup = $this->createActiveSubscribedBusiness('biz-lic-1', $t0);

        $token = $this->licenses->issueForBusiness('biz-lic-1', 'OWNER', 'owner-1', 'lic-idem-1', $t0->addMinutes(5));

        $this->assertSame(1, $token->token_version);
        $this->assertSame($key['key_id'], $token->key_id);
        $this->assertSame(259200, $token->verification_ttl_seconds);
        $this->assertSame(hash('sha256', $token->signed_payload), $token->payload_sha256);

        $decoded = $this->canonicalizer->decodeAndValidate($token->signed_payload);
        $this->assertSame(1, $decoded['schema_version']);
        $this->assertSame($token->id, $decoded['license_id']);
        $this->assertSame('biz-lic-1', $decoded['business_id']);
        $this->assertSame($setup['subscription']->id, $decoded['subscription_id']);
        $this->assertSame('ACTIVE', $decoded['subscription_status']);
        $this->assertSame($t0->addMinutes(5)->getTimestamp(), $decoded['issued_at']);
        $this->assertSame($t0->addSeconds(2592000)->getTimestamp(), $decoded['expires_at']);
        $this->assertSame(259200, $decoded['offline_verification_ttl_seconds']);
        $this->assertSame(['hr.attendance_face' => true, 'pos.basic' => true], $decoded['features']);
        $this->assertSame(['max_outlets' => ['period' => 'TOTAL', 'value' => 3]], $decoded['limits']);

        // Private key is never stored in DB or payload
        $this->assertStringNotContainsString($key['secret_b64'], $token->signed_payload);
        $this->assertFalse(Schema::hasColumn('license_signing_keys', 'private_key'));

        $verified = $this->verifier->verifyOrFail($token->signed_payload, $token->signature_base64, $t0->addHours(24));
        $this->assertSame($token->id, $verified['token']->id);
    }

    public function test_missing_invalid_or_mismatched_private_key_fails_closed(): void
    {
        $t0 = CarbonImmutable::create(2026, 6, 1, 10, 0, 0, 'UTC');
        $this->generateAndRegisterKey('ed25519-k1', false);
        $this->createActiveSubscribedBusiness('biz-key-err', $t0);

        // Missing private key
        config(['subscription.signing.active_key_id' => null, 'subscription.signing.active_private_key' => null]);
        try {
            $this->licenses->issueForBusiness('biz-key-err', 'OWNER', 'owner-1', null, $t0);
            $this->fail('Expected SIGNING_PRIVATE_KEY_MISSING.');
        } catch (SubscriptionException $e) {
            $this->assertSame('SIGNING_PRIVATE_KEY_MISSING', $e->errorCode);
        }

        // Invalid private key length/format
        config([
            'subscription.signing.active_key_id' => 'ed25519-k1',
            'subscription.signing.active_private_key' => base64_encode('too-short'),
        ]);
        try {
            $this->licenses->issueForBusiness('biz-key-err', 'OWNER', 'owner-1', null, $t0);
            $this->fail('Expected INVALID_PRIVATE_KEY.');
        } catch (SubscriptionException $e) {
            $this->assertSame('INVALID_PRIVATE_KEY', $e->errorCode);
        }

        // Mismatched private key (belongs to different keypair)
        $otherPair = sodium_crypto_sign_keypair();
        config([
            'subscription.signing.active_key_id' => 'ed25519-k1',
            'subscription.signing.active_private_key' => base64_encode(sodium_crypto_sign_secretkey($otherPair)),
        ]);
        sodium_memzero($otherPair);

        try {
            $this->licenses->issueForBusiness('biz-key-err', 'OWNER', 'owner-1', null, $t0);
            $this->fail('Expected SIGNING_KEY_MISMATCH.');
        } catch (SubscriptionException $e) {
            $this->assertSame('SIGNING_KEY_MISMATCH', $e->errorCode);
        }
    }

    public function test_payload_tampering_signature_tampering_and_hash_mismatch_fail_closed(): void
    {
        $t0 = CarbonImmutable::create(2026, 6, 1, 10, 0, 0, 'UTC');
        $this->generateAndRegisterKey('ed25519-tamper');
        $this->createActiveSubscribedBusiness('biz-tamper', $t0);
        $token = $this->licenses->issueForBusiness('biz-tamper', 'OWNER', 'owner-1', null, $t0);

        // 1. Payload tampering (change feature or expiry)
        $tamperedPayload = str_replace('"pos.basic":true', '"pos.basic":false', $token->signed_payload);
        $resPayload = $this->verifier->verify($tamperedPayload, $token->signature_base64, $t0->addMinute());
        $this->assertFalse($resPayload['valid']);
        $this->assertSame('INVALID_SIGNATURE', $resPayload['error_code']);

        // 2. Non-canonical whitespace tampering
        $nonCanonical = str_replace(':', ': ', $token->signed_payload);
        $resNonCanon = $this->verifier->verify($nonCanonical, $token->signature_base64, $t0->addMinute());
        $this->assertFalse($resNonCanon['valid']);
        $this->assertSame('NON_CANONICAL_PAYLOAD', $resNonCanon['error_code']);

        // 3. Signature tampering
        $rawSig = base64_decode($token->signature_base64, true);
        $rawSig[0] = chr(ord($rawSig[0]) ^ 0xFF);
        $resSig = $this->verifier->verify($token->signed_payload, base64_encode($rawSig), $t0->addMinute());
        $this->assertFalse($resSig['valid']);
        $this->assertSame('INVALID_SIGNATURE', $resSig['error_code']);

        // 4. Persisted payload hash mismatch
        DB::table('business_license_tokens')->where('id', $token->id)->update([
            'payload_sha256' => str_repeat('0', 64),
        ]);
        $resHash = $this->verifier->verify($token->signed_payload, $token->signature_base64, $t0->addMinute());
        $this->assertFalse($resHash['valid']);
        $this->assertSame('PAYLOAD_HASH_MISMATCH', $resHash['error_code']);
    }

    public function test_expired_or_ineligible_subscription_cannot_receive_license_and_expiry_is_capped(): void
    {
        $t0 = CarbonImmutable::create(2026, 6, 1, 10, 0, 0, 'UTC');
        $this->generateAndRegisterKey('ed25519-exp');
        $this->createActiveSubscribedBusiness('biz-exp', $t0, 43200); // 12-hour subscription

        // Issue at t0 + 1 hour -> remaining subscription validity is 11 hours (< 72h default TTL)
        $token = $this->licenses->issueForBusiness('biz-exp', 'OWNER', 'owner-1', null, $t0->addHour());
        $this->assertSame(259200, $token->verification_ttl_seconds);
        // License offline_valid_until must never exceed subscription_expires_at
        $this->assertSame($token->subscription_expires_at->toIso8601String(), $token->offline_valid_until->toIso8601String());
        $this->assertSame($t0->addHours(12)->toIso8601String(), $token->offline_valid_until->toIso8601String());

        // Cannot issue once subscription expires at t0 + 12 hours
        try {
            $this->licenses->issueForBusiness('biz-exp', 'OWNER', 'owner-1', null, $t0->addHours(12));
            $this->fail('Expected SUBSCRIPTION_NOT_ELIGIBLE_FOR_LICENSE.');
        } catch (SubscriptionException $e) {
            $this->assertSame('SUBSCRIPTION_NOT_ELIGIBLE_FOR_LICENSE', $e->errorCode);
        }

        // Verification of old token fails once subscription expires
        $resExpired = $this->verifier->verify($token->signed_payload, $token->signature_base64, $t0->addHours(12));
        $this->assertFalse($resExpired['valid']);
        $this->assertSame('LICENSE_EXPIRED', $resExpired['error_code']);
    }

    public function test_offline_ttl_default_custom_config_expiry_and_invalid_config_handling(): void
    {
        $t0 = CarbonImmutable::create(2026, 6, 1, 10, 0, 0, 'UTC');
        $this->generateAndRegisterKey('ed25519-ttl');
        $this->createActiveSubscribedBusiness('biz-ttl', $t0);

        // Default TTL is 259200s (72 hours)
        $this->assertSame(259200, $this->licenses->getValidatedOfflineTtlSeconds());
        $defaultToken = $this->licenses->issueForBusiness('biz-ttl', 'OWNER', 'owner-1', null, $t0);
        $this->assertTrue($this->verifier->verify($defaultToken->signed_payload, $defaultToken->signature_base64, $t0->addSeconds(259199))['valid']);

        $expiredWindow = $this->verifier->verify($defaultToken->signed_payload, $defaultToken->signature_base64, $t0->addSeconds(259200));
        $this->assertFalse($expiredWindow['valid']);
        $this->assertSame('OFFLINE_VERIFICATION_WINDOW_EXPIRED', $expiredWindow['error_code']);

        // Custom TTL (e.g. 4 hours = 14400s) is reflected in payload
        config(['subscription.offline_verification_ttl_seconds' => 14400]);
        $customToken = $this->licenses->issueForBusiness('biz-ttl', 'OWNER', 'owner-1', null, $t0->addMinutes(1));
        $decoded = $this->canonicalizer->decodeAndValidate($customToken->signed_payload);
        $this->assertSame(14400, $decoded['offline_verification_ttl_seconds']);
        // A configuration maximum above 72 hours cannot bypass the absolute cap.
        config([
            'subscription.offline_verification_ttl_max_seconds' => 2592000,
            'subscription.offline_verification_ttl_seconds' => 259201,
        ]);

        try {
            $this->licenses->issueForBusiness(
                'biz-ttl',
                'OWNER',
                'owner-1',
                null,
                $t0->addMinutes(2)
            );

            $this->fail('Expected INVALID_OFFLINE_TTL_CONFIG for TTL above 72 hours.');
        } catch (SubscriptionException $e) {
            $this->assertSame('INVALID_OFFLINE_TTL_CONFIG', $e->errorCode);
        }
        // Invalid TTL values fail safely
        foreach ([0, -100, 'not-an-int', 99999999, true] as $badTtl) {
            config(['subscription.offline_verification_ttl_seconds' => $badTtl]);
            try {
                $this->licenses->getValidatedOfflineTtlSeconds();
                $this->fail('Expected INVALID_OFFLINE_TTL_CONFIG.');
            } catch (SubscriptionException $e) {
                $this->assertSame('INVALID_OFFLINE_TTL_CONFIG', $e->errorCode);
            }
        }
    }

    public function test_key_rotation_retains_retired_public_key_and_revoked_key_invalidates_tokens(): void
    {
        $t0 = CarbonImmutable::create(2026, 6, 1, 10, 0, 0, 'UTC');
        $k1 = $this->generateAndRegisterKey('ed25519-rot-1');
        $this->createActiveSubscribedBusiness('biz-rot', $t0);

        $tokenK1 = $this->licenses->issueForBusiness('biz-rot', 'OWNER', 'owner-1', null, $t0);

        // Rotate to new key k2; k1 transitions to RETIRED and stays verifiable
        $pair2 = sodium_crypto_sign_keypair();
        $pub2B64 = base64_encode(sodium_crypto_sign_publickey($pair2));
        $sec2B64 = base64_encode(sodium_crypto_sign_secretkey($pair2));
        sodium_memzero($pair2);

        $this->keyManager->rotateActiveKey('ed25519-rot-2', $pub2B64, $t0->addHour());
        config([
            'subscription.signing.active_key_id' => 'ed25519-rot-2',
            'subscription.signing.active_private_key' => $sec2B64,
        ]);

        $this->assertSame(LicenseSigningKey::STATUS_RETIRED, LicenseSigningKey::where('key_id', $k1['key_id'])->value('status'));
        $this->assertTrue($this->verifier->verify($tokenK1->signed_payload, $tokenK1->signature_base64, $t0->addHours(2))['valid']);

        // Revoking k1 invalidates tokens signed with k1
        $this->keyManager->revokeKey($k1['key_id'], $t0->addHours(3));
        $afterRevoke = $this->verifier->verify($tokenK1->signed_payload, $tokenK1->signature_base64, $t0->addHours(4));
        $this->assertFalse($afterRevoke['valid']);
        $this->assertSame('SIGNING_KEY_REVOKED', $afterRevoke['error_code']);
    }

    public function test_explicit_revocation_token_version_invalidation_replay_prevention_and_schema_check(): void
    {
        $t0 = CarbonImmutable::create(2026, 6, 1, 10, 0, 0, 'UTC');
        $this->generateAndRegisterKey('ed25519-rev');
        $this->createActiveSubscribedBusiness('biz-rev', $t0);

        $v1 = $this->licenses->issueForBusiness('biz-rev', 'OWNER', 'owner-1', 'idem-v1', $t0);
        $v2 = $this->licenses->issueForBusiness('biz-rev', 'OWNER', 'owner-1', 'idem-v2', $t0->addMinutes(5));

        // Issuing v2 automatically supersedes v1 (only 1 unrevoked license per business)
        $this->assertSame(2, $v2->token_version);
        $this->assertTrue($v1->fresh()->isRevoked());
        $this->assertSame(1, BusinessLicenseToken::where('business_id', 'biz-rev')->whereNull('revoked_at')->count());

        // Replaying old v1 fails even if revoked_at were bypassed
        $replayV1 = $this->verifier->verify($v1->signed_payload, $v1->signature_base64, $t0->addMinutes(10));
        $this->assertFalse($replayV1['valid']);
        $this->assertSame('LICENSE_REVOKED', $replayV1['error_code']);

        DB::table('business_license_tokens')->where('id', $v1->id)->update(['revoked_at' => null]);
        $replayOldVersion = $this->verifier->verify($v1->signed_payload, $v1->signature_base64, $t0->addMinutes(10));
        $this->assertFalse($replayOldVersion['valid']);
        $this->assertSame('TOKEN_VERSION_SUPERSEDED', $replayOldVersion['error_code']);

        // Explicit revocation preserves record & audit trail and fails verification
        $revokedV2 = $this->licenses->revokeLicense('biz-rev', $v2->id, 'SUPERUSER', 'su-1', 'Compromised device', $t0->addMinutes(15));
        $this->assertTrue($revokedV2->isRevoked());
        $this->assertSame('Compromised device', $revokedV2->revocation_reason);
        $this->assertTrue(SubscriptionAuditLog::where('business_id', 'biz-rev')->where('event_type', 'LICENSE_REVOKED')->exists());

        $verifyRevoked = $this->verifier->verify($v2->signed_payload, $v2->signature_base64, $t0->addMinutes(20));
        $this->assertFalse($verifyRevoked['valid']);
        $this->assertSame('LICENSE_REVOKED', $verifyRevoked['error_code']);

        // Unsupported payload schema version fails closed
        $unsupportedPayload = str_replace('"schema_version":1', '"schema_version":99', $v2->signed_payload);
        $unsupportedRes = $this->verifier->verify($unsupportedPayload, $v2->signature_base64, $t0->addMinutes(20));
        $this->assertFalse($unsupportedRes['valid']);
        $this->assertSame('UNSUPPORTED_SCHEMA_VERSION', $unsupportedRes['error_code']);
    }

    public function test_idempotent_and_interleaved_concurrent_issuance_prevent_conflicting_active_licenses(): void
    {
        $t0 = CarbonImmutable::create(2026, 6, 1, 10, 0, 0, 'UTC');
        $this->generateAndRegisterKey('ed25519-conc');
        $this->createActiveSubscribedBusiness('biz-lic-conc', $t0);

        $t1 = $this->licenses->issueForBusiness('biz-lic-conc', 'OWNER', 'owner-1', 'same-key', $t0);
        $t1Replay = $this->licenses->issueForBusiness('biz-lic-conc', 'OWNER', 'owner-1', 'same-key', $t0->addSeconds(2));
        $this->assertSame($t1->id, $t1Replay->id);
        $this->assertSame(1, $t1Replay->token_version);

        // Interleaved second issuance without matching idempotency key produces token_version 2 and revokes token_version 1
        $t2 = $this->licenses->issueForBusiness('biz-lic-conc', 'OWNER', 'owner-1', 'other-key', $t0->addSeconds(5));
        $this->assertSame(2, $t2->token_version);
        $this->assertTrue($t1->fresh()->isRevoked());
        $this->assertFalse($t2->fresh()->isRevoked());
        $this->assertSame(1, BusinessLicenseToken::where('business_id', 'biz-lic-conc')->whereNull('revoked_at')->count());
    }

    public function test_key_lifecycle_audit_history_db_active_slot_and_audit_rollback(): void
    {
        $t0 = CarbonImmutable::create(2026, 6, 1, 10, 0, 0, 'UTC');
        $pair1 = sodium_crypto_sign_keypair();
        $pub1 = base64_encode(sodium_crypto_sign_publickey($pair1));
        $sec1 = base64_encode(sodium_crypto_sign_secretkey($pair1));
        sodium_memzero($pair1);

        $registered = $this->keyManager->registerPublicKey('key-audit-1', $pub1, true, $t0, 'su-admin-1', 'Initial key provisioning');
        $this->assertSame('ACTIVE', $registered->active_slot);

        $regAudit = AuditLog::where('module', 'license_signing_keys')->where('record_id', 'key-audit-1')->where('action', 'KEY_REGISTERED')->firstOrFail();
        $this->assertSame('su-admin-1', $regAudit->super_admin_id);
        $this->assertSame('2026-06-01 10:00:00', $regAudit->getRawOriginal('created_at'));
        $this->assertStringNotContainsString($sec1, json_encode($regAudit->toArray()));

        // DB constraint lsk_active_slot_unique prevents two ACTIVE keys even via raw DB insert
        $pair2 = sodium_crypto_sign_keypair();
        $pub2 = base64_encode(sodium_crypto_sign_publickey($pair2));
        sodium_memzero($pair2);

        try {
            DB::table('license_signing_keys')->insert([
                'key_id' => 'rogue-active-key',
                'algorithm' => 'Ed25519',
                'public_key_base64' => $pub2,
                'status' => 'ACTIVE',
                'active_slot' => 'ACTIVE',
                'activated_at' => $t0->format('Y-m-d H:i:s'),
                'created_at' => $t0->format('Y-m-d H:i:s'),
            ]);
            $this->fail('Expected QueryException on lsk_active_slot_unique.');
        } catch (QueryException $e) {
            $this->assertNotEmpty($e->getMessage());
        }

        // Rotation writes KEY_ROTATED audit and clears prior active_slot
        $this->keyManager->rotateActiveKey('key-audit-2', $pub2, $t0->addHour(), 'su-admin-2', 'Scheduled quarterly rotation');
        $this->assertNull($registered->fresh()->active_slot);
        $this->assertSame(1, LicenseSigningKey::where('status', LicenseSigningKey::STATUS_ACTIVE)->count());
        $rotAudit = AuditLog::where('module', 'license_signing_keys')->where('record_id', 'key-audit-2')->where('action', 'KEY_ROTATED')->firstOrFail();
        $this->assertSame('su-admin-2', $rotAudit->super_admin_id);
        $this->assertSame('key-audit-1', $rotAudit->previous_values['retired_keys'][0]['key_id']);

        // Revocation writes KEY_REVOKED audit
        $this->keyManager->revokeKey('key-audit-1', $t0->addHours(2), 'su-sec-1', 'Retired key decommissioned');
        $revAudit = AuditLog::where('module', 'license_signing_keys')->where('record_id', 'key-audit-1')->where('action', 'KEY_REVOKED')->firstOrFail();
        $this->assertSame('su-sec-1', $revAudit->super_admin_id);

        // Audit write failure rolls back key mutation atomically
        $pair3 = sodium_crypto_sign_keypair();
        $pub3 = base64_encode(sodium_crypto_sign_publickey($pair3));
        sodium_memzero($pair3);

        $failAudit = true;
        AuditLog::creating(function () use (&$failAudit): void {
            if ($failAudit) {
                throw new RuntimeException('Simulated audit persistence failure');
            }
        });

        try {
            $this->keyManager->rotateActiveKey('key-audit-3', $pub3, $t0->addHours(3), 'su-admin-3', 'Should rollback');
            $this->fail('Expected audit failure exception.');
        } catch (RuntimeException $e) {
            $this->assertSame('Simulated audit persistence failure', $e->getMessage());
        } finally {
            $failAudit = false;
        }

        $this->assertNull(LicenseSigningKey::where('key_id', 'key-audit-3')->first());
        $this->assertSame(LicenseSigningKey::STATUS_ACTIVE, LicenseSigningKey::where('key_id', 'key-audit-2')->value('status'));
    }

    public function test_malformed_private_keys_config_and_lock_timeout_fail_closed(): void
    {
        $t0 = CarbonImmutable::create(2026, 6, 1, 10, 0, 0, 'UTC');
        $this->generateAndRegisterKey('ed25519-cfg');
        $this->createActiveSubscribedBusiness('biz-cfg', $t0);

        // Malformed JSON in private_keys
        config(['subscription.signing.private_keys' => '{not-valid-json']);
        try {
            $this->licenses->issueForBusiness('biz-cfg', 'OWNER', 'owner-1', null, $t0);
            $this->fail('Expected INVALID_PRIVATE_KEY_CONFIG.');
        } catch (SubscriptionException $e) {
            $this->assertSame('INVALID_PRIVATE_KEY_CONFIG', $e->errorCode);
        }

        // Ambiguous whitespace key ID in private_keys
        $pair = sodium_crypto_sign_keypair();
        $sec = base64_encode(sodium_crypto_sign_secretkey($pair));
        sodium_memzero($pair);
        config(['subscription.signing.private_keys' => json_encode([' ed25519-cfg ' => $sec])]);
        try {
            $this->licenses->issueForBusiness('biz-cfg', 'OWNER', 'owner-1', null, $t0);
            $this->fail('Expected AMBIGUOUS_PRIVATE_KEY_CONFIG.');
        } catch (SubscriptionException $e) {
            $this->assertSame('AMBIGUOUS_PRIVATE_KEY_CONFIG', $e->errorCode);
        }

        // Lock acquisition timeout fails closed (SQLite Cache::lock simulation; MySQL uses GET_LOCK)
        config(['subscription.signing.private_keys' => null]);
        $fakeLock = $this->createMock(Lock::class);
        $fakeLock->method('block')->willThrowException(new LockTimeoutException('Busy'));
        Cache::shouldReceive('lock')->once()->andReturn($fakeLock);

        try {
            $this->keyManager->revokeKey('ed25519-cfg', $t0, 'su-1', 'Test timeout');
            $this->fail('Expected KEY_REGISTRY_LOCK_TIMEOUT.');
        } catch (SubscriptionException $e) {
            $this->assertSame('KEY_REGISTRY_LOCK_TIMEOUT', $e->errorCode);
        }
    }

    public function test_strict_canonical_payload_validation_rejects_unexpected_and_invalid_types(): void
    {
        $t0 = CarbonImmutable::create(2026, 6, 1, 10, 0, 0, 'UTC');
        $key = $this->generateAndRegisterKey('ed25519-strict');
        $this->createActiveSubscribedBusiness('biz-strict', $t0);
        $token = $this->licenses->issueForBusiness('biz-strict', 'OWNER', 'owner-1', 'strict-1', $t0);

        $base = json_decode($token->signed_payload, true);

        $signAndVerify = function (array $payload) use ($key, $t0): array {
            $bytes = $this->canonicalizer->encodeCanonical($payload);
            $pair = base64_decode($key['secret_b64'], true);
            $sig = $this->keyManager->signCanonicalBytes($bytes, $pair);

            return $this->verifier->verify($bytes, $sig, $t0->addMinute());
        };
        // 0. A correctly signed payload cannot exceed the 72-hour offline TTL cap.
$withOversizedTtl = $base;
$withOversizedTtl['offline_verification_ttl_seconds'] = 259201;

$oversizedBytes = $this->canonicalizer->encodeCanonical($withOversizedTtl);
$pair = base64_decode($key['secret_b64'], true);
$oversizedSignature = $this->keyManager->signCanonicalBytes($oversizedBytes, $pair);

// Temporarily align the test record with the modified signed payload.
$originalSignedPayload = $token->signed_payload;
$originalPayloadSha256 = $token->payload_sha256;

$token->forceFill([
    'signed_payload' => $oversizedBytes,
    'payload_sha256' => $this->canonicalizer->hashCanonical($oversizedBytes),
])->save();

$resOversizedTtl = $this->verifier->verify(
    $oversizedBytes,
    $oversizedSignature,
    $t0->addMinute()
);

// Restore the original test record before the remaining assertions.
$token->forceFill([
    'signed_payload' => $originalSignedPayload,
    'payload_sha256' => $originalPayloadSha256,
])->save();

$this->assertFalse($resOversizedTtl['valid']);
$this->assertSame('INVALID_OFFLINE_TTL', $resOversizedTtl['error_code']);
                // 1. Unexpected top-level field
        $withExtraTop = $base;
        $withExtraTop['admin_override'] = true;
        $resTop = $signAndVerify($withExtraTop);
        $this->assertFalse($resTop['valid']);
        $this->assertSame('UNEXPECTED_PAYLOAD_FIELD', $resTop['error_code']);
        // 2. Unexpected nested limit field
        $withExtraLimit = $base;
        $withExtraLimit['limits']['max_outlets']['extra'] = 'evil';
        $resExtraLimit = $signAndVerify($withExtraLimit);
        $this->assertFalse($resExtraLimit['valid']);
        $this->assertSame('UNEXPECTED_LIMIT_FIELD', $resExtraLimit['error_code']);

        // 3. Non-boolean feature value
        $withBadFeature = $base;
        $withBadFeature['features']['pos.basic'] = 1;
        $resBadFeature = $signAndVerify($withBadFeature);
        $this->assertFalse($resBadFeature['valid']);
        $this->assertSame('INVALID_FEATURE_VALUE', $resBadFeature['error_code']);

        // 4. Invalid limit period type
        $withBadPeriod = $base;
        $withBadPeriod['limits']['max_outlets']['period'] = 99;
        $resBadPeriod = $signAndVerify($withBadPeriod);
        $this->assertFalse($resBadPeriod['valid']);
        $this->assertSame('INVALID_LIMIT_PERIOD', $resBadPeriod['error_code']);

        // 5. Invalid limit value type
        $withBadValue = $base;
        $withBadValue['limits']['max_outlets']['value'] = '3';
        $resBadValue = $signAndVerify($withBadValue);
        $this->assertFalse($resBadValue['valid']);
        $this->assertSame('INVALID_LIMIT_VALUE', $resBadValue['error_code']);

        // 6. Valid empty feature and limit maps round-trip and verify cleanly
        $bizEmpty = $this->createBusiness('biz-empty-maps');
        $emptyPlan = Plan::create([
            'code' => 'empty_plan',
            'name' => 'Empty Features Plan',
            'visibility' => Plan::VISIBILITY_PUBLIC,
            'price_paise' => 1000,
            'currency' => 'INR',
            'duration_seconds' => 86400,
            'plan_version' => 1,
            'is_active' => true,
        ]);
        $this->purchases->purchasePublicPlan($bizEmpty->id, $emptyPlan->id, 'OWNER', 'owner-1', 'ptm-empty', SubscriptionPayment::GATEWAY_PAYTM, 'idem-empty', $t0);
        $emptyToken = $this->licenses->issueForBusiness($bizEmpty->id, 'OWNER', 'owner-1', 'lic-empty', $t0);
        $this->assertStringContainsString('"features":{}', $emptyToken->signed_payload);
        $this->assertStringContainsString('"limits":{}', $emptyToken->signed_payload);
        $this->assertTrue($this->verifier->verify($emptyToken->signed_payload, $emptyToken->signature_base64, $t0->addMinute())['valid']);

        // 7. Original valid payload still round-trips and verifies
        $this->assertTrue($this->verifier->verify($token->signed_payload, $token->signature_base64, $t0->addMinute())['valid']);
    }

    public function test_bounded_idempotency_lookup_avoids_scanning_subscription_audit_logs(): void
    {
        $t0 = CarbonImmutable::create(2026, 6, 1, 10, 0, 0, 'UTC');
        $this->generateAndRegisterKey('ed25519-idem');
        $this->createActiveSubscribedBusiness('biz-idem-bound', $t0);

        $issued = $this->licenses->issueForBusiness('biz-idem-bound', 'OWNER', 'owner-1', 'bounded-key-1', $t0);

        DB::flushQueryLog();
        DB::enableQueryLog();
        $replayed = $this->licenses->issueForBusiness('biz-idem-bound', 'OWNER', 'owner-1', 'bounded-key-1', $t0->addSeconds(3));
        $queries = collect(DB::getQueryLog())->pluck('query')->implode("\n");
        DB::disableQueryLog();

        $this->assertSame($issued->id, $replayed->id);
        $this->assertSame(1, $replayed->token_version);
        $this->assertStringContainsString('business_license_tokens', $queries);
        $this->assertStringNotContainsString('subscription_audit_logs', $queries);
    }
}
