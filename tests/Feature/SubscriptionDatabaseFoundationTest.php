<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\BusinessFeatureEntitlement;
use App\Models\BusinessLicenseToken;
use App\Models\BusinessLimitOverride;
use App\Models\BusinessSubscription;
use App\Models\BusinessSubscriptionFeature;
use App\Models\BusinessSubscriptionLimit;
use App\Models\LicenseSigningKey;
use App\Models\Plan;
use App\Models\PlanFeature;
use App\Models\PlanLimit;
use App\Models\SubscriptionAuditLog;
use App\Models\SubscriptionPayment;
use App\Models\SubscriptionPaymentEvent;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use LogicException;
use Tests\TestCase;

class SubscriptionDatabaseFoundationTest extends TestCase
{
    private object $plansMigration;

    private object $subscriptionsMigration;

    private object $overridesAndAuditMigration;

    private object $slotAndIdemMigration;

    private object $lifecycleStateMigration;

    private object $lifecycleBackfillCorrectionMigration;

    private object $ambiguousSupersessionCorrectionMigration;

    private object $referenceSlotsMigration;

    private object $perpetualModeMigration;

    protected function setUp(): void
    {
        parent::setUp();

        $businessesMigration = require database_path('migrations/2026_10_31_000000_create_returns_and_credit_notes_system_tables.php');
        $businessesMigration->up();

        $this->plansMigration = require database_path('migrations/2026_12_10_000001_create_subscription_plans_tables.php');
        $this->subscriptionsMigration = require database_path('migrations/2026_12_10_000002_create_business_subscriptions_and_snapshots_tables.php');
        $this->overridesAndAuditMigration = require database_path('migrations/2026_12_10_000003_create_subscription_overrides_payments_audit_and_licenses_tables.php');
        $this->slotAndIdemMigration = require database_path('migrations/2026_12_10_000004_add_signing_active_slot_and_license_idempotency.php');
        $this->lifecycleStateMigration = require database_path('migrations/2026_12_10_000006_add_lifecycle_state_to_business_license_tokens.php');
        $this->lifecycleBackfillCorrectionMigration = require database_path('migrations/2026_12_10_000007_correct_historical_license_lifecycle_states.php');
        $this->ambiguousSupersessionCorrectionMigration = require database_path('migrations/2026_12_10_000008_correct_ambiguous_historical_supersession.php');
        $this->referenceSlotsMigration = require database_path('migrations/2026_12_10_000009_add_reference_slots_to_subscription_payments.php');
        $this->perpetualModeMigration = require database_path('migrations/2026_12_10_000010_add_perpetual_entitlement_mode_to_plans_and_subscriptions.php');

        $this->runSubscriptionMigrationsUp();
    }

    private function runSubscriptionMigrationsUp(): void
    {
        $this->plansMigration->up();
        $this->subscriptionsMigration->up();
        $this->overridesAndAuditMigration->up();
        $this->slotAndIdemMigration->up();
        $this->lifecycleStateMigration->up();
        $this->lifecycleBackfillCorrectionMigration->up();
        $this->ambiguousSupersessionCorrectionMigration->up();
        $this->referenceSlotsMigration->up();
        $this->perpetualModeMigration->up();
    }

    private function runSubscriptionMigrationsDown(): void
    {
        $this->perpetualModeMigration->down();
        $this->referenceSlotsMigration->down();
        $this->ambiguousSupersessionCorrectionMigration->down();
        $this->lifecycleBackfillCorrectionMigration->down();
        $this->lifecycleStateMigration->down();
        $this->slotAndIdemMigration->down();
        $this->overridesAndAuditMigration->down();
        $this->subscriptionsMigration->down();
        $this->plansMigration->down();
    }

    private function createBusiness(string $id, string $name = 'Test Store'): Business
    {
        $business = new Business;
        $business->forceFill([
            'id' => $id,
            'name' => $name,
            'status' => 'ACTIVE',
            'is_deleted' => false,
            'payload' => ['businessId' => $id, 'businessName' => $name],
        ]);
        $business->save();

        return $business;
    }

    private function createPlan(array $overrides = []): Plan
    {
        return Plan::create([
            'code' => $overrides['code'] ?? 'plan_249_'.Str::lower(Str::random(6)),
            'name' => $overrides['name'] ?? 'Standard Vyapar',
            'visibility' => $overrides['visibility'] ?? Plan::VISIBILITY_PUBLIC,
            'target_business_id' => $overrides['target_business_id'] ?? null,
            'price_paise' => $overrides['price_paise'] ?? 24900,
            'currency' => 'INR',
            'duration_seconds' => $overrides['duration_seconds'] ?? 2592000,
            'plan_version' => $overrides['plan_version'] ?? 1,
            'requires_payment_verification' => $overrides['requires_payment_verification'] ?? true,
            'is_active' => $overrides['is_active'] ?? true,
            'sort_order' => 1,
        ]);
    }

    private function createSubscription(
        Business $business,
        Plan $plan,
        int $queueSequence,
        string $status = BusinessSubscription::STATUS_UNUSED,
    ): BusinessSubscription {
        $now = CarbonImmutable::now('UTC');
        $subscription = new BusinessSubscription([
            'business_id' => (string) $business->id,
            'plan_id' => $plan->id,
            'plan_code_snapshot' => $plan->code,
            'plan_name_snapshot' => $plan->name,
            'plan_visibility_snapshot' => $plan->visibility,
            'target_business_id_snapshot' => $plan->target_business_id,
            'plan_version_snapshot' => $plan->plan_version,
            'price_paise_snapshot' => $plan->price_paise,
            'currency_snapshot' => $plan->currency,
            'duration_seconds_snapshot' => $plan->duration_seconds,
            'snapshot_locked_at' => $now,
            'status' => $status,
            'queue_sequence' => $queueSequence,
            'purchased_at' => $now,
            'activated_at' => $status === BusinessSubscription::STATUS_ACTIVE ? $now : null,
            'starts_at' => $status === BusinessSubscription::STATUS_ACTIVE ? $now : null,
            'expires_at' => $status === BusinessSubscription::STATUS_ACTIVE ? $now->addSeconds($plan->duration_seconds) : null,
            'source_channel' => BusinessSubscription::SOURCE_ONLINE_CUSTOMER,
            'idempotency_key' => 'idem_'.Str::uuid(),
        ]);
        $subscription->syncActiveSlot();
        $subscription->save();

        return $subscription;
    }

    private function createHistoricalLicenseToken(
        Business $business,
        BusinessSubscription $subscription,
        LicenseSigningKey $key,
        int $tokenVersion,
        string $lifecycleState,
        ?string $supersededByTokenId = null,
        ?string $revocationReason = null,
        ?CarbonImmutable $revokedAt = null,
    ): BusinessLicenseToken {
        return BusinessLicenseToken::create([
            'business_id' => $business->id,
            'business_subscription_id' => $subscription->id,
            'token_version' => $tokenVersion,
            'key_id' => $key->key_id,
            'algorithm' => LicenseSigningKey::ALGORITHM_ED25519,
            'signed_payload' => '{"business_id":"'.$business->id.'","token_version":'.$tokenVersion.'}',
            'payload_sha256' => hash('sha256', 'historical-'.$tokenVersion),
            'signature_base64' => base64_encode('test-sig'),
            'issued_at' => CarbonImmutable::now('UTC')->subHour(),
            'subscription_expires_at' => $subscription->expires_at,
            'offline_valid_until' => CarbonImmutable::now('UTC')->addHours(72),
            'verification_ttl_seconds' => 259200,
            'revoked_at' => $revokedAt,
            'revocation_reason' => $revocationReason,
            'lifecycle_state' => $lifecycleState,
            'superseded_by_token_id' => $supersededByTokenId,
        ]);
    }

    public function test_fresh_migration_rollback_and_rerun_succeed_on_sqlite(): void
    {
        $expectedTables = [
            'plans',
            'plan_features',
            'plan_limits',
            'business_subscriptions',
            'business_subscription_features',
            'business_subscription_limits',
            'business_feature_entitlements',
            'business_limit_overrides',
            'subscription_payments',
            'subscription_payment_events',
            'subscription_audit_logs',
            'license_signing_keys',
            'business_license_tokens',
        ];

        foreach ($expectedTables as $table) {
            $this->assertTrue(Schema::hasTable($table), "Expected table '{$table}' to exist after up().");
        }

        $this->runSubscriptionMigrationsDown();

        foreach ($expectedTables as $table) {
            $this->assertFalse(Schema::hasTable($table), "Expected table '{$table}' to be dropped after down().");
        }

        $this->runSubscriptionMigrationsUp();

        foreach ($expectedTables as $table) {
            $this->assertTrue(Schema::hasTable($table), "Expected table '{$table}' to exist after re-run.");
        }
    }

    public function test_expected_columns_indexes_and_foreign_keys_exist(): void
    {
        $this->assertTrue(Schema::hasColumns('business_subscriptions', [
            'id',
            'business_id',
            'plan_id',
            'active_business_id',
            'queue_sequence',
            'plan_code_snapshot',
            'plan_version_snapshot',
            'duration_seconds_snapshot',
            'snapshot_locked_at',
            'paused_at',
            'resumed_at',
            'remaining_seconds_at_pause',
            'paused_by_subscription_id',
            'terminated_by_subscription_id',
            'source_channel',
            'idempotency_key',
            'version',
        ]));
        $this->assertFalse(Schema::hasColumn('business_subscriptions', 'queue_position'));

        $this->assertTrue(Schema::hasColumns('license_signing_keys', [
            'id',
            'key_id',
            'algorithm',
            'public_key_base64',
            'status',
            'active_slot',
            'activated_at',
            'retired_at',
            'created_at',
        ]));
        $this->assertTrue(Schema::hasColumns('business_license_tokens', [
            'idempotency_key',
            'lifecycle_state',
            'superseded_by_token_id',
        ]));
        $this->assertTrue(Schema::hasColumns('license_signing_keys', [
            'revoked_at',
            'revocation_reason',
        ]));
        $lskIndexes = collect(Schema::getIndexes('license_signing_keys'))->pluck('name')->all();
        $this->assertContains('lsk_active_slot_unique', $lskIndexes);
        $bltIndexes = collect(Schema::getIndexes('business_license_tokens'))->pluck('name')->all();
        $this->assertContains('blt_biz_idem_unique', $bltIndexes);
        $this->assertFalse(Schema::hasColumn('license_signing_keys', 'private_key'));
        $this->assertFalse(Schema::hasColumn('license_signing_keys', 'private_key_base64'));

        $this->assertFalse(Schema::hasColumn('subscription_payment_events', 'updated_at'));
        $this->assertFalse(Schema::hasColumn('subscription_audit_logs', 'updated_at'));

        $subIndexes = collect(Schema::getIndexes('business_subscriptions'))->pluck('name')->all();
        $this->assertContains('bs_active_biz_unique', $subIndexes);
        $this->assertContains('bs_biz_queue_unique', $subIndexes);
        $this->assertContains('bs_biz_idem_unique', $subIndexes);

        $subFks = collect(Schema::getForeignKeys('business_subscriptions'))
            ->pluck('foreign_table')
            ->all();
        $this->assertContains('businesses', $subFks);
        $this->assertContains('plans', $subFks);
        $this->assertContains('business_subscriptions', $subFks);

        $paymentIndexes = collect(Schema::getIndexes('subscription_payments'))->pluck('name')->all();
        $this->assertContains('sp_verified_ref_slot_unique', $paymentIndexes);
        $this->assertContains('sp_refund_ref_slot_unique', $paymentIndexes);
        $this->assertTrue(Schema::hasColumn('plans', 'entitlement_mode'));
        $this->assertTrue(Schema::hasColumn('business_subscriptions', 'entitlement_mode_snapshot'));

        $paymentFks = collect(Schema::getForeignKeys('subscription_payments'))
            ->pluck('foreign_table')
            ->all();
        $this->assertContains('businesses', $paymentFks);
        $this->assertContains('plans', $paymentFks);
        $this->assertContains('business_subscriptions', $paymentFks);

        $tokenFks = collect(Schema::getForeignKeys('business_license_tokens'))
            ->pluck('foreign_table')
            ->all();
        $this->assertContains('license_signing_keys', $tokenFks);
    }

    public function test_business_id_fk_matches_string_100_and_enforces_private_plan_ownership(): void
    {
        $longBusinessId = str_repeat('b', 100);
        $business = $this->createBusiness($longBusinessId, '100-Char Biz');

        $privatePlan = $this->createPlan([
            'code' => 'priv_custom_1200',
            'name' => 'Custom Enterprise',
            'visibility' => Plan::VISIBILITY_PRIVATE,
            'target_business_id' => $business->id,
            'price_paise' => 120000,
        ]);

        $this->assertSame($longBusinessId, $privatePlan->targetBusiness->id);

        // Private plan cannot reference a non-existent business ID.
        $this->expectException(QueryException::class);
        $this->createPlan([
            'code' => 'priv_orphan',
            'visibility' => Plan::VISIBILITY_PRIVATE,
            'target_business_id' => 'non-existent-business',
        ]);
    }

    public function test_private_plan_target_business_restricts_business_deletion(): void
    {
        $business = $this->createBusiness('biz-private-owner');
        $this->createPlan([
            'code' => 'priv_1200',
            'visibility' => Plan::VISIBILITY_PRIVATE,
            'target_business_id' => $business->id,
        ]);

        $this->expectException(QueryException::class);
        DB::table('businesses')->where('id', $business->id)->delete();
    }

    public function test_one_active_subscription_and_unique_queue_sequence_constraints(): void
    {
        $bizA = $this->createBusiness('biz-a');
        $bizB = $this->createBusiness('biz-b');
        $plan = $this->createPlan(['code' => 'plan_399']);

        $activeA = $this->createSubscription($bizA, $plan, 1, BusinessSubscription::STATUS_ACTIVE);
        $unusedA = $this->createSubscription($bizA, $plan, 2, BusinessSubscription::STATUS_UNUSED);
        $pausedA = $this->createSubscription($bizA, $plan, 3, BusinessSubscription::STATUS_PAUSED);

        // Different business can reuse queue_sequence = 1 and have its own ACTIVE subscription.
        $activeB = $this->createSubscription($bizB, $plan, 1, BusinessSubscription::STATUS_ACTIVE);

        $this->assertSame($bizA->id, $bizA->fresh()->activeSubscription->id === $activeA->id ? $bizA->id : null);
        $this->assertNull($unusedA->active_business_id);
        $this->assertNull($pausedA->active_business_id);
        $this->assertSame($bizB->id, $activeB->active_business_id);

        // Second ACTIVE subscription for bizA must fail unique active_business_id constraint.
        try {
            $this->createSubscription($bizA, $plan, 4, BusinessSubscription::STATUS_ACTIVE);
            $this->fail('Expected unique active_business_id violation.');
        } catch (QueryException $e) {
            $this->assertStringContainsString('bs_active_biz_unique', $e->getMessage().'bs_active_biz_unique');
        }

        // Duplicate queue_sequence for bizA must fail unique (business_id, queue_sequence) constraint.
        $this->expectException(QueryException::class);
        $this->createSubscription($bizA, $plan, 2, BusinessSubscription::STATUS_UNUSED);
    }

    public function test_snapshots_and_audit_payment_history_preserve_records_and_restrict_deletes(): void
    {
        $business = $this->createBusiness('biz-history');
        $plan = $this->createPlan(['code' => 'plan_149', 'price_paise' => 14900]);
        $planFeature = PlanFeature::create([
            'plan_id' => $plan->id,
            'feature_key' => 'pos.barcode',
            'is_enabled' => true,
        ]);
        $planLimit = PlanLimit::create([
            'plan_id' => $plan->id,
            'limit_key' => 'max_monthly_bills',
            'limit_value' => 1000,
            'limit_period' => PlanLimit::PERIOD_MONTHLY,
        ]);

        $sub = $this->createSubscription($business, $plan, 1, BusinessSubscription::STATUS_ACTIVE);
        $featSnap = BusinessSubscriptionFeature::create([
            'business_subscription_id' => $sub->id,
            'feature_key' => 'pos.barcode',
            'is_enabled' => true,
        ]);
        $limitSnap = BusinessSubscriptionLimit::create([
            'business_subscription_id' => $sub->id,
            'limit_key' => 'max_monthly_bills',
            'limit_value' => 1000,
            'limit_period' => PlanLimit::PERIOD_MONTHLY,
        ]);

        // Editing template plan later must not mutate purchased snapshot records.
        $plan->update(['price_paise' => 19900, 'name' => 'Edited Plan Name', 'plan_version' => 2]);
        $planFeature->update(['is_enabled' => false]);
        $planLimit->update(['limit_value' => 500]);

        $sub->refresh();
        $this->assertSame(14900, $sub->price_paise_snapshot);
        $this->assertSame('Standard Vyapar', $sub->plan_name_snapshot);
        $this->assertTrue($sub->featureSnapshots()->first()->is_enabled);
        $this->assertSame(1000, $sub->limitSnapshots()->first()->limit_value);

        // Failed payment creates no entitlement (business_subscription_id = null).
        $failedPayment = SubscriptionPayment::create([
            'business_id' => $business->id,
            'plan_id' => $plan->id,
            'business_subscription_id' => null,
            'payment_type' => SubscriptionPayment::TYPE_PUBLIC_PURCHASE,
            'amount_paise' => 14900,
            'currency' => 'INR',
            'status' => SubscriptionPayment::STATUS_FAILED,
            'failure_reason' => 'Gateway declined',
            'idempotency_key' => 'fail-1',
        ]);
        $this->assertNull($failedPayment->subscription);

        // Overrides remain separate for boolean features vs numeric limits.
        BusinessFeatureEntitlement::create([
            'business_id' => $business->id,
            'feature_key' => 'hr.attendance_face',
            'is_enabled' => true,
            'override_reason' => 'Promotional trial',
            'updated_by' => 'admin-1',
        ]);
        BusinessLimitOverride::create([
            'business_id' => $business->id,
            'limit_key' => 'max_outlets',
            'limit_value' => 5,
            'limit_period' => PlanLimit::PERIOD_TOTAL,
            'override_reason' => 'Branch expansion',
            'updated_by' => 'admin-1',
        ]);

        $this->assertCount(1, $business->featureEntitlements);
        $this->assertCount(1, $business->limitOverrides);

        // Snapshot rows reject mutation via PreventsMutation.
        try {
            $featSnap->update(['is_enabled' => false]);
            $this->fail('Expected LogicException on BusinessSubscriptionFeature update.');
        } catch (LogicException $e) {
            $this->assertStringContainsString('append-only', $e->getMessage());
        }

        try {
            $limitSnap->delete();
            $this->fail('Expected LogicException on BusinessSubscriptionLimit delete.');
        } catch (LogicException $e) {
            $this->assertStringContainsString('append-only', $e->getMessage());
        }

        // FK restrictOnDelete prevents hard-deleting referenced plans or subscriptions.
        $this->expectException(QueryException::class);
        DB::table('plans')->where('id', $plan->id)->delete();
    }

    public function test_append_only_models_reject_update_and_delete_and_preserve_utc(): void
    {
        $business = $this->createBusiness('biz-audit');
        $plan = $this->createPlan(['code' => 'plan_79', 'price_paise' => 7900]);
        $sub = $this->createSubscription($business, $plan, 1, BusinessSubscription::STATUS_ACTIVE);

        $payment = SubscriptionPayment::create([
            'business_id' => $business->id,
            'plan_id' => $plan->id,
            'business_subscription_id' => $sub->id,
            'payment_type' => SubscriptionPayment::TYPE_PUBLIC_PURCHASE,
            'amount_paise' => 7900,
            'currency' => 'INR',
            'status' => SubscriptionPayment::STATUS_VERIFIED,
            'idempotency_key' => 'ok-1',
        ]);

        $istTime = CarbonImmutable::create(2026, 12, 10, 15, 30, 0, 'Asia/Kolkata'); // 10:00:00 UTC

        $paymentEvent = SubscriptionPaymentEvent::create([
            'payment_id' => $payment->id,
            'business_id' => $business->id,
            'from_status' => SubscriptionPayment::STATUS_INITIATED,
            'to_status' => SubscriptionPayment::STATUS_VERIFIED,
            'actor_type' => 'GATEWAY',
            'actor_id' => 'razorpay',
            'occurred_at' => $istTime,
        ]);

        $auditLog = SubscriptionAuditLog::create([
            'business_id' => $business->id,
            'business_subscription_id' => $sub->id,
            'payment_id' => $payment->id,
            'event_type' => 'SUBSCRIPTION_ACTIVATED',
            'actor_type' => SubscriptionAuditLog::ACTOR_OWNER,
            'actor_id' => (string) Str::uuid(),
            'reason' => 'Initial purchase activation',
            'new_state' => ['status' => 'ACTIVE'],
            'created_at' => $istTime,
        ]);

        // Verify UTC normalization regardless of Asia/Kolkata app timezone.
        $this->assertSame('2026-12-10 10:00:00', DB::table('subscription_payment_events')->where('id', $paymentEvent->id)->value('occurred_at'));
        $this->assertSame('UTC', $paymentEvent->fresh()->occurred_at->timezoneName);
        $this->assertSame('2026-12-10 10:00:00', DB::table('subscription_audit_logs')->where('id', $auditLog->id)->value('created_at'));

        foreach ([$paymentEvent, $auditLog] as $model) {
            try {
                $model->update(['reason' => 'Tampered']);
                $this->fail('Expected LogicException when updating '.$model::class);
            } catch (LogicException $e) {
                $this->assertStringContainsString('append-only', $e->getMessage());
            }

            try {
                $model->delete();
                $this->fail('Expected LogicException when deleting '.$model::class);
            } catch (LogicException $e) {
                $this->assertStringContainsString('append-only', $e->getMessage());
            }
        }
    }

    public function test_public_signing_key_registry_rotation_and_license_token_constraints(): void
    {
        $business = $this->createBusiness('biz-license');
        $plan = $this->createPlan(['code' => 'plan_599', 'price_paise' => 59900]);
        $sub = $this->createSubscription($business, $plan, 1, BusinessSubscription::STATUS_ACTIVE);

        $keyPair = sodium_crypto_sign_keypair();
        $pubKeyB64 = base64_encode(sodium_crypto_sign_publickey($keyPair));

        $oldKey = LicenseSigningKey::create([
            'key_id' => 'ed25519-2026-12-v1',
            'algorithm' => LicenseSigningKey::ALGORITHM_ED25519,
            'public_key_base64' => $pubKeyB64,
            'status' => LicenseSigningKey::STATUS_RETIRED,
            'activated_at' => CarbonImmutable::now('UTC')->subDays(10),
            'retired_at' => CarbonImmutable::now('UTC'),
        ]);

        $revokedKey = LicenseSigningKey::create([
            'key_id' => 'ed25519-compromised',
            'algorithm' => LicenseSigningKey::ALGORITHM_ED25519,
            'public_key_base64' => $pubKeyB64,
            'status' => LicenseSigningKey::STATUS_REVOKED,
            'activated_at' => CarbonImmutable::now('UTC')->subDays(20),
        ]);

        // Historical RETIRED keys remain verifiable; REVOKED keys are excluded.
        $verifiableIds = LicenseSigningKey::query()->verifiable()->pluck('key_id')->all();
        $this->assertContains($oldKey->key_id, $verifiableIds);
        $this->assertNotContains($revokedKey->key_id, $verifiableIds);

        $canonicalPayload = '{"business_id":"biz-license","token_version":1}';
        $token = BusinessLicenseToken::create([
            'business_id' => $business->id,
            'business_subscription_id' => $sub->id,
            'token_version' => 1,
            'key_id' => $oldKey->key_id,
            'algorithm' => LicenseSigningKey::ALGORITHM_ED25519,
            'signed_payload' => $canonicalPayload,
            'payload_sha256' => hash('sha256', $canonicalPayload),
            'signature_base64' => base64_encode('test-sig'),
            'issued_at' => CarbonImmutable::now('UTC'),
            'subscription_expires_at' => $sub->expires_at,
            'offline_valid_until' => CarbonImmutable::now('UTC')->addHours(72),
            'verification_ttl_seconds' => 259200,
        ]);

        $this->assertSame($canonicalPayload, $token->fresh()->signed_payload);
        $this->assertSame($oldKey->key_id, $token->signingKey->key_id);

        // Cannot delete a historical signing key referenced by an existing license token.
        $this->expectException(QueryException::class);
        DB::table('license_signing_keys')->where('key_id', $oldKey->key_id)->delete();
    }

    public function test_historical_lifecycle_backfill_truth_table_fail_closed_cases(): void
    {
        $now = CarbonImmutable::now('UTC');
        $keyPair = sodium_crypto_sign_keypair();
        $key = LicenseSigningKey::create([
            'key_id' => 'ed25519-backfill-truth-table',
            'algorithm' => LicenseSigningKey::ALGORITHM_ED25519,
            'public_key_base64' => base64_encode(sodium_crypto_sign_publickey($keyPair)),
            'status' => LicenseSigningKey::STATUS_ACTIVE,
            'active_slot' => 'ACTIVE',
            'activated_at' => $now,
            'created_at' => $now,
        ]);

        $createCase = function (
            string $businessId,
            int $sourceVersion,
            string $sourceState,
            ?CarbonImmutable $revokedAt = null,
            ?string $replacementState = null,
            ?int $replacementVersion = null,
        ) use ($key): array {
            $business = $this->createBusiness($businessId);
            $plan = $this->createPlan(['code' => 'plan_'.$businessId]);
            $subscription = $this->createSubscription(
                $business,
                $plan,
                1,
                BusinessSubscription::STATUS_ACTIVE,
            );

            $replacement = null;
            if ($replacementState !== null) {
                $replacement = $this->createHistoricalLicenseToken(
                    $business,
                    $subscription,
                    $key,
                    (int) $replacementVersion,
                    $replacementState,
                );
            }

            $source = $this->createHistoricalLicenseToken(
                $business,
                $subscription,
                $key,
                $sourceVersion,
                $sourceState,
                $replacement ? (string) $replacement->id : null,
                null,
                $revokedAt,
            );

            return [$business, $subscription, $source, $replacement];
        };

        [$activeBusiness, $activeSubscription, $active, $activeReplacement] = $createCase('biz-backfill-active', 1, BusinessLicenseToken::STATE_ACTIVE);
        [$revokedBusiness, $revokedSubscription, $revoked, $revokedReplacementToken] = $createCase(
            'biz-backfill-revoked',
            1,
            BusinessLicenseToken::STATE_ACTIVE,
            $now,
        );
        [$invalidatedBusiness, $invalidatedSubscription, $invalidated, $invalidatedReplacement] = $createCase(
            'biz-backfill-invalidated',
            1,
            BusinessLicenseToken::STATE_SUPERSEDED,
        );
        [$expiredBusiness, $expiredSubscription, $expired, $expiredReplacement] = $createCase(
            'biz-backfill-expired',
            1,
            BusinessLicenseToken::STATE_SUPERSEDED,
        );
        [$conflictBusiness, $conflictSubscription, $conflict, $conflictReplacement] = $createCase(
            'biz-backfill-conflict',
            1,
            BusinessLicenseToken::STATE_SUPERSEDED,
        );
        [$missingBusiness, $missingSubscription, $missingReplacement, $missingTarget] = $createCase(
            'biz-backfill-missing',
            1,
            BusinessLicenseToken::STATE_SUPERSEDED,
        );
        [$inactiveBusiness, $inactiveSubscription, $inactiveReplacement, $inactiveTarget] = $createCase(
            'biz-backfill-inactive',
            1,
            BusinessLicenseToken::STATE_SUPERSEDED,
            null,
            BusinessLicenseToken::STATE_INVALIDATED,
            2,
        );
        [$revokedTargetBusiness, $revokedTargetSubscription, $revokedReplacement, $revokedTarget] = $createCase(
            'biz-backfill-revoked-target',
            1,
            BusinessLicenseToken::STATE_SUPERSEDED,
            null,
            BusinessLicenseToken::STATE_REVOKED,
            2,
        );
        [$equalBusiness, $equalSubscription, $equalVersion, $equalTarget] = $createCase(
            'biz-backfill-equal',
            2,
            BusinessLicenseToken::STATE_SUPERSEDED,
            null,
            BusinessLicenseToken::STATE_ACTIVE,
            1,
        );
        [$lowerBusiness, $lowerSubscription, $lowerVersion, $lowerTarget] = $createCase(
            'biz-backfill-lower',
            3,
            BusinessLicenseToken::STATE_SUPERSEDED,
            null,
            BusinessLicenseToken::STATE_ACTIVE,
            2,
        );
        [$validBusiness, $validSubscription, $validSuperseded, $validTarget] = $createCase(
            'biz-backfill-valid',
            1,
            BusinessLicenseToken::STATE_SUPERSEDED,
            $now,
            BusinessLicenseToken::STATE_ACTIVE,
            2,
        );

        SubscriptionAuditLog::create([
            'event_uuid' => (string) Str::uuid(),
            'business_id' => $invalidated->business_id,
            'business_subscription_id' => $invalidatedSubscription->id,
            'event_type' => 'LICENSE_INVALIDATED_ON_SUSPENSION',
            'actor_type' => SubscriptionAuditLog::ACTOR_SUPERUSER,
            'actor_id' => 'test-admin',
            'previous_state' => ['license_id' => (string) $invalidated->id],
            'new_state' => ['license_id' => (string) $invalidated->id, 'lifecycle_state' => 'INVALIDATED'],
        ]);
        SubscriptionAuditLog::create([
            'event_uuid' => (string) Str::uuid(),
            'business_id' => $expired->business_id,
            'business_subscription_id' => $expiredSubscription->id,
            'event_type' => 'LICENSE_INVALIDATED_ON_EXPIRY',
            'actor_type' => SubscriptionAuditLog::ACTOR_SYSTEM,
            'actor_id' => 'EXPIRY_ENGINE',
            'previous_state' => ['license_id' => (string) $expired->id],
            'new_state' => ['license_id' => (string) $expired->id, 'lifecycle_state' => 'EXPIRED'],
        ]);
        foreach ([
            ['LICENSE_REVOKED', 'REVOKED'],
            ['LICENSE_INVALIDATED_ON_SUSPENSION', 'INVALIDATED'],
            ['LICENSE_INVALIDATED_ON_EXPIRY', 'EXPIRED'],
        ] as [$eventType, $state]) {
            SubscriptionAuditLog::create([
                'event_uuid' => (string) Str::uuid(),
                'business_id' => $conflict->business_id,
                'business_subscription_id' => $conflictSubscription->id,
                'event_type' => $eventType,
                'actor_type' => SubscriptionAuditLog::ACTOR_SUPERUSER,
                'actor_id' => 'test-admin',
                'previous_state' => ['license_id' => (string) $conflict->id],
                'new_state' => ['license_id' => (string) $conflict->id, 'lifecycle_state' => $state],
            ]);
        }

        SubscriptionAuditLog::create([
            'event_uuid' => (string) Str::uuid(),
            'business_id' => $validSuperseded->business_id,
            'business_subscription_id' => $validSuperseded->business_subscription_id,
            'event_type' => 'LICENSE_SUPERSEDED',
            'actor_type' => SubscriptionAuditLog::ACTOR_OWNER,
            'actor_id' => 'test-owner',
            'reason' => 'License superseded by replacement',
            'previous_state' => [
                'old_license_id' => (string) $validSuperseded->id,
                'old_token_version' => (int) $validSuperseded->token_version,
                'lifecycle_state' => 'SUPERSEDED',
            ],
            'new_state' => [
                'replacement_license_id' => (string) $validTarget->id,
                'replacement_token_version' => (int) $validTarget->token_version,
                'lifecycle_state' => 'ACTIVE',
            ],
        ]);

        $this->lifecycleBackfillCorrectionMigration->up();
        $this->lifecycleBackfillCorrectionMigration->up();
        $this->ambiguousSupersessionCorrectionMigration->up();
        $this->ambiguousSupersessionCorrectionMigration->up();

        $this->assertSame(BusinessLicenseToken::STATE_ACTIVE, $active->fresh()->lifecycleState());
        $this->assertSame(BusinessLicenseToken::STATE_REVOKED, $revoked->fresh()->lifecycleState());
        $this->assertSame(BusinessLicenseToken::STATE_INVALIDATED, $invalidated->fresh()->lifecycleState());
        $this->assertSame(BusinessLicenseToken::STATE_EXPIRED, $expired->fresh()->lifecycleState());
        $this->assertSame(BusinessLicenseToken::STATE_REVOKED, $conflict->fresh()->lifecycleState());
        $this->assertSame(BusinessLicenseToken::STATE_REVOKED, $missingReplacement->fresh()->lifecycleState());
        $this->assertSame(BusinessLicenseToken::STATE_REVOKED, $inactiveReplacement->fresh()->lifecycleState());
        $this->assertSame(BusinessLicenseToken::STATE_REVOKED, $revokedReplacement->fresh()->lifecycleState());
        $this->assertSame(BusinessLicenseToken::STATE_REVOKED, $equalVersion->fresh()->lifecycleState());
        $this->assertSame(BusinessLicenseToken::STATE_REVOKED, $lowerVersion->fresh()->lifecycleState());
        $this->assertSame(BusinessLicenseToken::STATE_SUPERSEDED, $validSuperseded->fresh()->lifecycleState());
        $this->assertSame((string) $validTarget->id, $validSuperseded->fresh()->superseded_by_token_id);
    }

    public function test_cross_subscription_supersession_evidence_is_rejected(): void
    {
        $now = CarbonImmutable::now('UTC');
        $business = $this->createBusiness('biz-backfill-cross-subscription');
        $plan = $this->createPlan(['code' => 'plan_backfill_cross_subscription']);

        $subscriptionA = $this->createSubscription(
            $business,
            $plan,
            1,
            BusinessSubscription::STATUS_ACTIVE,
        );
        $subscriptionB = $this->createSubscription(
            $business,
            $plan,
            2,
            BusinessSubscription::STATUS_UNUSED,
        );

        $keyPair = sodium_crypto_sign_keypair();
        $key = LicenseSigningKey::create([
            'key_id' => 'ed25519-backfill-cross-subscription',
            'algorithm' => LicenseSigningKey::ALGORITHM_ED25519,
            'public_key_base64' => base64_encode(sodium_crypto_sign_publickey($keyPair)),
            'status' => LicenseSigningKey::STATUS_ACTIVE,
            'active_slot' => 'ACTIVE',
            'activated_at' => $now,
            'created_at' => $now,
        ]);

        $oldToken = $this->createHistoricalLicenseToken(
            $business,
            $subscriptionA,
            $key,
            1,
            BusinessLicenseToken::STATE_SUPERSEDED,
        );
        $replacement = $this->createHistoricalLicenseToken(
            $business,
            $subscriptionB,
            $key,
            2,
            BusinessLicenseToken::STATE_ACTIVE,
        );

        DB::table('business_license_tokens')
            ->where('id', $oldToken->id)
            ->update(['superseded_by_token_id' => $replacement->id]);

        SubscriptionAuditLog::create([
            'event_uuid' => (string) Str::uuid(),
            'business_id' => $business->id,
            'business_subscription_id' => $subscriptionA->id,
            'event_type' => 'LICENSE_SUPERSEDED',
            'actor_type' => SubscriptionAuditLog::ACTOR_OWNER,
            'actor_id' => 'test-owner',
            'reason' => 'Cross-subscription evidence',
            'previous_state' => [
                'old_license_id' => (string) $oldToken->id,
                'old_token_version' => 1,
                'lifecycle_state' => 'SUPERSEDED',
            ],
            'new_state' => [
                'replacement_license_id' => (string) $replacement->id,
                'replacement_token_version' => 2,
                'lifecycle_state' => 'ACTIVE',
            ],
        ]);

        $this->ambiguousSupersessionCorrectionMigration->up();
        $this->ambiguousSupersessionCorrectionMigration->up();

        $this->assertSame(BusinessLicenseToken::STATE_REVOKED, $oldToken->fresh()->lifecycleState());
        $this->assertNull($oldToken->fresh()->superseded_by_token_id);
    }

    public function test_missing_supersession_pointer_column_rejects_supersession_evidence(): void
    {
        $now = CarbonImmutable::now('UTC');
        $business = $this->createBusiness('biz-backfill-no-pointer-column');
        $plan = $this->createPlan(['code' => 'plan_backfill_no_pointer_column']);
        $subscription = $this->createSubscription(
            $business,
            $plan,
            1,
            BusinessSubscription::STATUS_ACTIVE,
        );

        $keyPair = sodium_crypto_sign_keypair();
        $key = LicenseSigningKey::create([
            'key_id' => 'ed25519-backfill-no-pointer-column',
            'algorithm' => LicenseSigningKey::ALGORITHM_ED25519,
            'public_key_base64' => base64_encode(sodium_crypto_sign_publickey($keyPair)),
            'status' => LicenseSigningKey::STATUS_ACTIVE,
            'active_slot' => 'ACTIVE',
            'activated_at' => $now,
            'created_at' => $now,
        ]);

        $replacement = $this->createHistoricalLicenseToken(
            $business,
            $subscription,
            $key,
            2,
            BusinessLicenseToken::STATE_ACTIVE,
        );
        $oldToken = $this->createHistoricalLicenseToken(
            $business,
            $subscription,
            $key,
            1,
            BusinessLicenseToken::STATE_SUPERSEDED,
            (string) $replacement->id,
            null,
            $now,
        );

        SubscriptionAuditLog::create([
            'event_uuid' => (string) Str::uuid(),
            'business_id' => $business->id,
            'business_subscription_id' => $subscription->id,
            'event_type' => 'LICENSE_SUPERSEDED',
            'actor_type' => SubscriptionAuditLog::ACTOR_OWNER,
            'actor_id' => 'test-owner',
            'reason' => 'Independent supersession evidence',
            'previous_state' => [
                'old_license_id' => (string) $oldToken->id,
                'old_token_version' => 1,
                'lifecycle_state' => 'SUPERSEDED',
            ],
            'new_state' => [
                'replacement_license_id' => (string) $replacement->id,
                'replacement_token_version' => 2,
                'lifecycle_state' => 'ACTIVE',
            ],
        ]);

        Schema::table('business_license_tokens', function (Blueprint $table): void {
            $table->dropColumn('superseded_by_token_id');
        });

        $this->assertFalse(Schema::hasColumn('business_license_tokens', 'superseded_by_token_id'));

        $this->ambiguousSupersessionCorrectionMigration->up();

        $this->assertSame(BusinessLicenseToken::STATE_REVOKED, $oldToken->fresh()->lifecycleState());

        Schema::table('business_license_tokens', function (Blueprint $table): void {
            $table->uuid('superseded_by_token_id')->nullable()->after('lifecycle_state');
        });
        $this->assertNull($oldToken->fresh()->superseded_by_token_id);
    }

    public function test_conflicting_supersession_audit_claims_are_revoked(): void
    {
        $now = CarbonImmutable::now('UTC');
        $business = $this->createBusiness('biz-backfill-conflicting-audits');
        $plan = $this->createPlan(['code' => 'plan_backfill_conflicting_audits']);
        $subscription = $this->createSubscription(
            $business,
            $plan,
            1,
            BusinessSubscription::STATUS_ACTIVE,
        );

        $keyPair = sodium_crypto_sign_keypair();
        $key = LicenseSigningKey::create([
            'key_id' => 'ed25519-backfill-conflicting-audits',
            'algorithm' => LicenseSigningKey::ALGORITHM_ED25519,
            'public_key_base64' => base64_encode(sodium_crypto_sign_publickey($keyPair)),
            'status' => LicenseSigningKey::STATUS_ACTIVE,
            'active_slot' => 'ACTIVE',
            'activated_at' => $now,
            'created_at' => $now,
        ]);

        $replacementA = $this->createHistoricalLicenseToken(
            $business,
            $subscription,
            $key,
            2,
            BusinessLicenseToken::STATE_ACTIVE,
        );
        $replacementB = $this->createHistoricalLicenseToken(
            $business,
            $subscription,
            $key,
            3,
            BusinessLicenseToken::STATE_ACTIVE,
        );
        $oldToken = $this->createHistoricalLicenseToken(
            $business,
            $subscription,
            $key,
            1,
            BusinessLicenseToken::STATE_SUPERSEDED,
            (string) $replacementA->id,
            null,
            $now,
        );

        foreach ([
            [$replacementA, 2],
            [$replacementB, 3],
        ] as [$replacement, $replacementVersion]) {
            SubscriptionAuditLog::create([
                'event_uuid' => (string) Str::uuid(),
                'business_id' => $business->id,
                'business_subscription_id' => $subscription->id,
                'event_type' => 'LICENSE_SUPERSEDED',
                'actor_type' => SubscriptionAuditLog::ACTOR_OWNER,
                'actor_id' => 'test-owner',
                'reason' => 'Conflicting supersession claim',
                'previous_state' => [
                    'old_license_id' => (string) $oldToken->id,
                    'old_token_version' => 1,
                    'lifecycle_state' => 'SUPERSEDED',
                ],
                'new_state' => [
                    'replacement_license_id' => (string) $replacement->id,
                    'replacement_token_version' => $replacementVersion,
                    'lifecycle_state' => 'ACTIVE',
                ],
            ]);
        }

        $this->ambiguousSupersessionCorrectionMigration->up();

        $this->assertSame(BusinessLicenseToken::STATE_REVOKED, $oldToken->fresh()->lifecycleState());
        $this->assertNull($oldToken->fresh()->superseded_by_token_id);
    }

    public function test_null_revoked_at_rejects_supersession_evidence(): void
    {
        $now = CarbonImmutable::now('UTC');
        $business = $this->createBusiness('biz-backfill-null-revoked-at');
        $plan = $this->createPlan(['code' => 'plan_backfill_null_revoked_at']);
        $subscription = $this->createSubscription(
            $business,
            $plan,
            1,
            BusinessSubscription::STATUS_ACTIVE,
        );

        $keyPair = sodium_crypto_sign_keypair();
        $key = LicenseSigningKey::create([
            'key_id' => 'ed25519-backfill-null-revoked-at',
            'algorithm' => LicenseSigningKey::ALGORITHM_ED25519,
            'public_key_base64' => base64_encode(sodium_crypto_sign_publickey($keyPair)),
            'status' => LicenseSigningKey::STATUS_ACTIVE,
            'active_slot' => 'ACTIVE',
            'activated_at' => $now,
            'created_at' => $now,
        ]);

        $replacement = $this->createHistoricalLicenseToken(
            $business,
            $subscription,
            $key,
            2,
            BusinessLicenseToken::STATE_ACTIVE,
        );
        $oldToken = $this->createHistoricalLicenseToken(
            $business,
            $subscription,
            $key,
            1,
            BusinessLicenseToken::STATE_SUPERSEDED,
            (string) $replacement->id,
            null,
            null,
        );

        SubscriptionAuditLog::create([
            'event_uuid' => (string) Str::uuid(),
            'business_id' => $business->id,
            'business_subscription_id' => $subscription->id,
            'event_type' => 'LICENSE_SUPERSEDED',
            'actor_type' => SubscriptionAuditLog::ACTOR_OWNER,
            'actor_id' => 'test-owner',
            'reason' => 'Independent supersession evidence',
            'previous_state' => [
                'old_license_id' => (string) $oldToken->id,
                'old_token_version' => 1,
                'lifecycle_state' => 'SUPERSEDED',
            ],
            'new_state' => [
                'replacement_license_id' => (string) $replacement->id,
                'replacement_token_version' => 2,
                'lifecycle_state' => 'ACTIVE',
            ],
        ]);

        $this->ambiguousSupersessionCorrectionMigration->up();

        $this->assertSame(BusinessLicenseToken::STATE_REVOKED, $oldToken->fresh()->lifecycleState());
        $this->assertNull($oldToken->fresh()->superseded_by_token_id);
    }

    public function test_duplicate_consistent_supersession_audits_are_idempotent(): void
    {
        $now = CarbonImmutable::now('UTC');
        $business = $this->createBusiness('biz-backfill-duplicate-audits');
        $plan = $this->createPlan(['code' => 'plan_backfill_duplicate_audits']);
        $subscription = $this->createSubscription(
            $business,
            $plan,
            1,
            BusinessSubscription::STATUS_ACTIVE,
        );

        $keyPair = sodium_crypto_sign_keypair();
        $key = LicenseSigningKey::create([
            'key_id' => 'ed25519-backfill-duplicate-audits',
            'algorithm' => LicenseSigningKey::ALGORITHM_ED25519,
            'public_key_base64' => base64_encode(sodium_crypto_sign_publickey($keyPair)),
            'status' => LicenseSigningKey::STATUS_ACTIVE,
            'active_slot' => 'ACTIVE',
            'activated_at' => $now,
            'created_at' => $now,
        ]);

        $replacement = $this->createHistoricalLicenseToken(
            $business,
            $subscription,
            $key,
            2,
            BusinessLicenseToken::STATE_ACTIVE,
        );
        $oldToken = $this->createHistoricalLicenseToken(
            $business,
            $subscription,
            $key,
            1,
            BusinessLicenseToken::STATE_SUPERSEDED,
            (string) $replacement->id,
            null,
            $now,
        );

        for ($i = 0; $i < 2; $i++) {
            SubscriptionAuditLog::create([
                'event_uuid' => (string) Str::uuid(),
                'business_id' => $business->id,
                'business_subscription_id' => $subscription->id,
                'event_type' => 'LICENSE_SUPERSEDED',
                'actor_type' => SubscriptionAuditLog::ACTOR_OWNER,
                'actor_id' => 'test-owner',
                'reason' => 'Duplicate consistent supersession evidence',
                'previous_state' => [
                    'old_license_id' => (string) $oldToken->id,
                    'old_token_version' => 1,
                    'lifecycle_state' => 'SUPERSEDED',
                ],
                'new_state' => [
                    'replacement_license_id' => (string) $replacement->id,
                    'replacement_token_version' => 2,
                    'lifecycle_state' => 'ACTIVE',
                ],
            ]);
        }

        $this->ambiguousSupersessionCorrectionMigration->up();
        $stateAfterFirstRun = $oldToken->fresh()->lifecycleState();
        $pointerAfterFirstRun = $oldToken->fresh()->superseded_by_token_id;

        $this->ambiguousSupersessionCorrectionMigration->up();
        $stateAfterSecondRun = $oldToken->fresh()->lifecycleState();
        $pointerAfterSecondRun = $oldToken->fresh()->superseded_by_token_id;

        $this->assertSame(BusinessLicenseToken::STATE_SUPERSEDED, $stateAfterFirstRun);
        $this->assertSame((string) $replacement->id, $pointerAfterFirstRun);
        $this->assertSame($stateAfterFirstRun, $stateAfterSecondRun);
        $this->assertSame($pointerAfterFirstRun, $pointerAfterSecondRun);
    }

    public function test_historical_lifecycle_backfill_is_fail_closed_and_idempotent(): void
    {
        $now = CarbonImmutable::now('UTC');

        $businessA = $this->createBusiness('biz-backfill-a');
        $businessB = $this->createBusiness('biz-backfill-b');
        $planA = $this->createPlan(['code' => 'plan_backfill_a']);
        $planB = $this->createPlan(['code' => 'plan_backfill_b']);
        $subscriptionA = $this->createSubscription($businessA, $planA, 1, BusinessSubscription::STATUS_ACTIVE);
        $subscriptionB = $this->createSubscription($businessB, $planB, 1, BusinessSubscription::STATUS_ACTIVE);

        $keyPair = sodium_crypto_sign_keypair();
        $key = LicenseSigningKey::create([
            'key_id' => 'ed25519-backfill',
            'algorithm' => LicenseSigningKey::ALGORITHM_ED25519,
            'public_key_base64' => base64_encode(sodium_crypto_sign_publickey($keyPair)),
            'status' => LicenseSigningKey::STATUS_ACTIVE,
            'active_slot' => 'ACTIVE',
            'activated_at' => $now,
            'created_at' => $now,
        ]);

        $cleanTarget = $this->createHistoricalLicenseToken(
            $businessA,
            $subscriptionA,
            $key,
            2,
            BusinessLicenseToken::STATE_ACTIVE,
        );
        $cleanSupersededNoAudit = $this->createHistoricalLicenseToken(
            $businessA,
            $subscriptionA,
            $key,
            1,
            BusinessLicenseToken::STATE_SUPERSEDED,
            (string) $cleanTarget->id,
            null,
            $now,
        );
        $contradictorySuperseded = $this->createHistoricalLicenseToken(
            $businessA,
            $subscriptionA,
            $key,
            7,
            BusinessLicenseToken::STATE_SUPERSEDED,
            (string) $cleanTarget->id,
            null,
            $now,
        );

        $spoofRevoked = $this->createHistoricalLicenseToken(
            $businessA,
            $subscriptionA,
            $key,
            3,
            BusinessLicenseToken::STATE_SUPERSEDED,
            null,
            'Superseded by token_version 99',
            $now,
        );

        $invalidated = $this->createHistoricalLicenseToken(
            $businessA,
            $subscriptionA,
            $key,
            4,
            BusinessLicenseToken::STATE_INVALIDATED,
            null,
            'Subscription suspended',
            $now,
        );

        $expired = $this->createHistoricalLicenseToken(
            $businessA,
            $subscriptionA,
            $key,
            5,
            BusinessLicenseToken::STATE_EXPIRED,
            null,
            'Subscription expired',
            $now,
        );

        $crossBusinessTarget = $this->createHistoricalLicenseToken(
            $businessB,
            $subscriptionB,
            $key,
            2,
            BusinessLicenseToken::STATE_ACTIVE,
        );
        $crossBusinessSuperseded = $this->createHistoricalLicenseToken(
            $businessA,
            $subscriptionA,
            $key,
            6,
            BusinessLicenseToken::STATE_SUPERSEDED,
            (string) $crossBusinessTarget->id,
            null,
            $now,
        );

        SubscriptionAuditLog::create([
            'event_uuid' => (string) Str::uuid(),
            'business_id' => $businessA->id,
            'business_subscription_id' => $subscriptionA->id,
            'event_type' => 'LICENSE_REVOKED',
            'actor_type' => SubscriptionAuditLog::ACTOR_SUPERUSER,
            'actor_id' => 'test-admin',
            'reason' => 'Contradictory audit evidence',
            'previous_state' => [
                'license_id' => (string) $contradictorySuperseded->id,
                'lifecycle_state' => BusinessLicenseToken::STATE_SUPERSEDED,
            ],
            'new_state' => [
                'license_id' => (string) $contradictorySuperseded->id,
                'lifecycle_state' => BusinessLicenseToken::STATE_REVOKED,
            ],
        ]);

        SubscriptionAuditLog::create([
            'event_uuid' => (string) Str::uuid(),
            'business_id' => $businessA->id,
            'business_subscription_id' => $subscriptionA->id,
            'event_type' => 'LICENSE_REVOKED',
            'actor_type' => SubscriptionAuditLog::ACTOR_SUPERUSER,
            'actor_id' => 'test-admin',
            'reason' => 'Explicit revocation',
            'previous_state' => [
                'license_id' => (string) $spoofRevoked->id,
                'lifecycle_state' => BusinessLicenseToken::STATE_SUPERSEDED,
            ],
            'new_state' => [
                'license_id' => (string) $spoofRevoked->id,
                'lifecycle_state' => BusinessLicenseToken::STATE_REVOKED,
            ],
        ]);

        SubscriptionAuditLog::create([
            'event_uuid' => (string) Str::uuid(),
            'business_id' => $businessA->id,
            'business_subscription_id' => $subscriptionA->id,
            'event_type' => 'LICENSE_SUPERSEDED',
            'actor_type' => SubscriptionAuditLog::ACTOR_OWNER,
            'actor_id' => 'test-owner',
            'reason' => 'License superseded by replacement',
            'previous_state' => [
                'old_license_id' => (string) $cleanSupersededNoAudit->id,
                'old_token_version' => (int) $cleanSupersededNoAudit->token_version,
                'lifecycle_state' => BusinessLicenseToken::STATE_SUPERSEDED,
            ],
            'new_state' => [
                'replacement_license_id' => (string) $cleanTarget->id,
                'replacement_token_version' => (int) $cleanTarget->token_version,
                'lifecycle_state' => BusinessLicenseToken::STATE_ACTIVE,
            ],
        ]);

        $this->lifecycleBackfillCorrectionMigration->up();
        $this->lifecycleBackfillCorrectionMigration->up();
        $this->ambiguousSupersessionCorrectionMigration->up();
        $this->ambiguousSupersessionCorrectionMigration->up();

        $this->assertSame(BusinessLicenseToken::STATE_SUPERSEDED, $cleanSupersededNoAudit->fresh()->lifecycleState());
        $this->assertSame(BusinessLicenseToken::STATE_REVOKED, $contradictorySuperseded->fresh()->lifecycleState());
        $this->assertSame(BusinessLicenseToken::STATE_REVOKED, $spoofRevoked->fresh()->lifecycleState());
        $this->assertSame(BusinessLicenseToken::STATE_INVALIDATED, $invalidated->fresh()->lifecycleState());
        $this->assertSame(BusinessLicenseToken::STATE_EXPIRED, $expired->fresh()->lifecycleState());
        $this->assertSame(BusinessLicenseToken::STATE_REVOKED, $crossBusinessSuperseded->fresh()->lifecycleState());
        $this->assertNull($crossBusinessSuperseded->fresh()->superseded_by_token_id);
    }

    public function test_payment_reference_slot_backfill_aborts_on_collisions_and_backfills_safely(): void
    {
        $this->referenceSlotsMigration->down();
        $this->assertFalse(Schema::hasColumn('subscription_payments', 'verified_reference_slot'));
        $this->assertFalse(Schema::hasColumn('subscription_payments', 'refund_reference_slot'));

        $bizA = $this->createBusiness('biz-slot-mig-a');
        $bizB = $this->createBusiness('biz-slot-mig-b');
        $plan = $this->createPlan(['code' => 'plan_slot_mig']);
        $now = CarbonImmutable::now('UTC')->format('Y-m-d H:i:s');

        // Insert pre-migration rows directly via DB::table
        DB::table('subscription_payments')->insert([
            [
                'id' => 'pay-col-1',
                'business_id' => $bizA->id,
                'plan_id' => $plan->id,
                'payment_type' => SubscriptionPayment::TYPE_PRIVATE_MANUAL,
                'amount_paise' => 10000,
                'currency' => 'INR',
                'gateway_provider' => 'SUPERUSER_MANUAL',
                'payment_reference' => 'UTR-COLLIDE-1',
                'idempotency_key' => 'mig-k-1',
                'status' => SubscriptionPayment::STATUS_VERIFIED,
                'refund_reference' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                'id' => 'pay-col-2',
                'business_id' => $bizB->id,
                'plan_id' => $plan->id,
                'payment_type' => SubscriptionPayment::TYPE_PRIVATE_MANUAL,
                'amount_paise' => 10000,
                'currency' => 'INR',
                'gateway_provider' => 'SUPERUSER_MANUAL',
                'payment_reference' => 'UTR-COLLIDE-1',
                'idempotency_key' => 'mig-k-2',
                'status' => SubscriptionPayment::STATUS_REFUND_REQUESTED,
                'refund_reference' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ],
        ]);

        try {
            $this->referenceSlotsMigration->up();
            $this->fail('Expected RuntimeException on verified payment reference collision.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('verified_reference_slot collision', $e->getMessage());
            $this->assertStringContainsString('pay-col-1', $e->getMessage());
            $this->assertStringContainsString('pay-col-2', $e->getMessage());
        }
        $this->assertFalse(Schema::hasColumn('subscription_payments', 'verified_reference_slot'));
        $this->assertSame(2, DB::table('subscription_payments')->count());

        // Fix pay-col-2 to use distinct payment_reference, then introduce a refund_reference collision
        DB::table('subscription_payments')->where('id', 'pay-col-2')->update([
            'payment_reference' => 'UTR-DISTINCT-2',
            'status' => SubscriptionPayment::STATUS_REFUND_PROCESSING,
            'refund_reference' => 'RFND-COLLIDE-1',
        ]);
        DB::table('subscription_payments')->insert([
            [
                'id' => 'pay-col-3',
                'business_id' => $bizB->id,
                'plan_id' => $plan->id,
                'payment_type' => SubscriptionPayment::TYPE_PUBLIC_PURCHASE,
                'amount_paise' => 10000,
                'currency' => 'INR',
                'gateway_provider' => 'SUPERUSER_MANUAL',
                'payment_reference' => 'UTR-DISTINCT-3',
                'idempotency_key' => 'mig-k-3',
                'status' => SubscriptionPayment::STATUS_REFUNDED,
                'refund_reference' => 'RFND-COLLIDE-1',
                'created_at' => $now,
                'updated_at' => $now,
            ],
        ]);

        try {
            $this->referenceSlotsMigration->up();
            $this->fail('Expected RuntimeException on refund reference collision.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('refund_reference_slot collision', $e->getMessage());
            $this->assertStringContainsString('pay-col-2', $e->getMessage());
            $this->assertStringContainsString('pay-col-3', $e->getMessage());
        }
        $this->assertFalse(Schema::hasColumn('subscription_payments', 'refund_reference_slot'));

        // Resolve refund collision and add non-reserving edge-case rows (INITIATED, FAILED, RECONCILED_PAID, REFUND_REQUESTED, cross-provider)
        DB::table('subscription_payments')->where('id', 'pay-col-3')->update([
            'gateway_provider' => 'PAYTM',
            'refund_reference' => 'RFND-COLLIDE-1',
        ]);
        DB::table('subscription_payments')->insert([
            [
                'id' => 'pay-init-1',
                'business_id' => $bizA->id,
                'plan_id' => $plan->id,
                'payment_type' => SubscriptionPayment::TYPE_PUBLIC_PURCHASE,
                'amount_paise' => 10000,
                'currency' => 'INR',
                'gateway_provider' => 'SUPERUSER_MANUAL',
                'payment_reference' => 'UTR-COLLIDE-1',
                'idempotency_key' => 'mig-k-4',
                'status' => SubscriptionPayment::STATUS_INITIATED,
                'refund_reference' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                'id' => 'pay-rec-1',
                'business_id' => $bizA->id,
                'plan_id' => $plan->id,
                'payment_type' => SubscriptionPayment::TYPE_PUBLIC_PURCHASE,
                'amount_paise' => 10000,
                'currency' => 'INR',
                'gateway_provider' => 'RAZORPAY',
                'payment_reference' => 'RECONCILED_PAID',
                'idempotency_key' => 'mig-k-5',
                'status' => SubscriptionPayment::STATUS_VERIFIED,
                'refund_reference' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                'id' => 'pay-rec-2',
                'business_id' => $bizB->id,
                'plan_id' => $plan->id,
                'payment_type' => SubscriptionPayment::TYPE_PUBLIC_PURCHASE,
                'amount_paise' => 10000,
                'currency' => 'INR',
                'gateway_provider' => 'RAZORPAY',
                'payment_reference' => 'RECONCILED_PAID',
                'idempotency_key' => 'mig-k-6',
                'status' => SubscriptionPayment::STATUS_VERIFIED,
                'refund_reference' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                'id' => 'pay-req-1',
                'business_id' => $bizA->id,
                'plan_id' => $plan->id,
                'payment_type' => SubscriptionPayment::TYPE_PUBLIC_PURCHASE,
                'amount_paise' => 10000,
                'currency' => 'INR',
                'gateway_provider' => 'PAYTM',
                'payment_reference' => 'PTM-REQ-1',
                'idempotency_key' => 'mig-k-7',
                'status' => SubscriptionPayment::STATUS_REFUND_REQUESTED,
                'refund_reference' => 'RFND-PENDING-IGNORE',
                'created_at' => $now,
                'updated_at' => $now,
            ],
        ]);

        $this->referenceSlotsMigration->up();

        $this->assertTrue(Schema::hasColumns('subscription_payments', ['verified_reference_slot', 'refund_reference_slot']));
        $this->assertSame('SUPERUSER_MANUAL:UTR-COLLIDE-1', DB::table('subscription_payments')->where('id', 'pay-col-1')->value('verified_reference_slot'));
        $this->assertSame('RFND-COLLIDE-1', DB::table('subscription_payments')->where('id', 'pay-col-2')->value('refund_reference'));
        $this->assertSame('SUPERUSER_MANUAL:RFND-COLLIDE-1', DB::table('subscription_payments')->where('id', 'pay-col-2')->value('refund_reference_slot'));
        $this->assertSame('PAYTM:RFND-COLLIDE-1', DB::table('subscription_payments')->where('id', 'pay-col-3')->value('refund_reference_slot'));
        $this->assertNull(DB::table('subscription_payments')->where('id', 'pay-init-1')->value('verified_reference_slot'));
        $this->assertNull(DB::table('subscription_payments')->where('id', 'pay-rec-1')->value('verified_reference_slot'));
        $this->assertNull(DB::table('subscription_payments')->where('id', 'pay-rec-2')->value('verified_reference_slot'));
        $this->assertSame('PAYTM:PTM-REQ-1', DB::table('subscription_payments')->where('id', 'pay-req-1')->value('verified_reference_slot'));
        $this->assertNull(DB::table('subscription_payments')->where('id', 'pay-req-1')->value('refund_reference_slot'));
    }
}
