<?php

namespace Tests\Feature;

use App\Exceptions\SubscriptionException;
use App\Models\Business;
use App\Models\BusinessFeatureEntitlement;
use App\Models\BusinessLimitOverride;
use App\Models\BusinessSubscription;
use App\Models\Plan;
use App\Models\PlanFeature;
use App\Models\PlanLimit;
use App\Models\SubscriptionAuditLog;
use App\Models\SubscriptionPayment;
use App\Models\SubscriptionPaymentEvent;
use App\Services\Subscription\Ed25519KeyManager;
use App\Services\Subscription\SubscriptionEntitlementService;
use App\Services\Subscription\SubscriptionLedgerService;
use App\Services\Subscription\SubscriptionLicenseService;
use App\Services\Subscription\SubscriptionLifecycleService;
use App\Services\Subscription\SubscriptionPurchaseService;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use LogicException;
use ReflectionClass;
use RuntimeException;
use Tests\TestCase;

class SubscriptionLifecycleEngineTest extends TestCase
{
    private SubscriptionPurchaseService $purchases;

    private SubscriptionLifecycleService $lifecycle;

    private SubscriptionEntitlementService $entitlements;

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
        (require database_path('migrations/2026_12_10_000009_add_reference_slots_to_subscription_payments.php'))->up();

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

        $this->purchases = app(SubscriptionPurchaseService::class);
        $this->lifecycle = app(SubscriptionLifecycleService::class);
        $this->entitlements = app(SubscriptionEntitlementService::class);
    }

    private function createBusiness(string $id, string $name = 'Demo Mart'): Business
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

    /**
     * @param  array<string, bool>  $features
     * @param  array<string, ?int>  $limits
     */
    private function createPlan(
        string $code,
        int $pricePaise,
        array $features = ['pos.basic' => true],
        array $limits = ['max_outlets' => 1],
        string $visibility = Plan::VISIBILITY_PUBLIC,
        ?string $targetBusinessId = null,
        int $durationSeconds = 2592000,
    ): Plan {
        $plan = Plan::create([
            'code' => $code,
            'name' => strtoupper($code),
            'visibility' => $visibility,
            'target_business_id' => $targetBusinessId,
            'price_paise' => $pricePaise,
            'currency' => 'INR',
            'duration_seconds' => $durationSeconds,
            'plan_version' => 1,
            'requires_payment_verification' => true,
            'is_active' => true,
            'sort_order' => 1,
        ]);

        foreach ($features as $key => $enabled) {
            PlanFeature::create([
                'plan_id' => $plan->id,
                'feature_key' => $key,
                'is_enabled' => $enabled,
            ]);
        }

        foreach ($limits as $key => $val) {
            PlanLimit::create([
                'plan_id' => $plan->id,
                'limit_key' => $key,
                'limit_value' => $val,
                'limit_period' => PlanLimit::PERIOD_TOTAL,
            ]);
        }

        return $plan;
    }

    public function test_public_queue_arbitrary_switching_natural_expiry_and_zero_grace_period(): void
    {
        $biz = $this->createBusiness('biz-seq-1');
        $p49 = $this->createPlan('p49', 4900, ['pos.basic' => true], ['max_outlets' => 1]);
        $p199 = $this->createPlan('p199', 19900, ['pos.basic' => true, 'pos.barcode' => true], ['max_outlets' => 2]);
        $p299 = $this->createPlan('p299', 29900, ['pos.basic' => true, 'inventory.batches' => true], ['max_outlets' => 3]);
        $p399 = $this->createPlan('p399', 39900, ['pos.basic' => true, 'hr.attendance_face' => true], ['max_outlets' => 5]);

        $t0 = CarbonImmutable::create(2026, 1, 15, 10, 0, 0, 'UTC');

        $s49 = $this->purchases->purchasePublicPlan($biz->id, $p49->id, 'OWNER', 'owner-1', 'pay-49', 'RAZORPAY', 'k-49', $t0)['subscription'];
        $s199 = $this->purchases->purchasePublicPlan($biz->id, $p199->id, 'OWNER', 'owner-1', 'pay-199', 'RAZORPAY', 'k-199', $t0->addMinutes(1))['subscription'];
        $s299 = $this->purchases->purchasePublicPlan($biz->id, $p299->id, 'OWNER', 'owner-1', 'pay-299', 'RAZORPAY', 'k-299', $t0->addMinutes(2))['subscription'];
        $s399 = $this->purchases->purchasePublicPlan($biz->id, $p399->id, 'OWNER', 'owner-1', 'pay-399', 'RAZORPAY', 'k-399', $t0->addMinutes(3))['subscription'];

        $this->assertSame(BusinessSubscription::STATUS_ACTIVE, $s49->status);
        $this->assertSame('2026-02-14T10:00:00+00:00', $s49->expires_at->toIso8601String());
        $this->assertSame([1, 2, 3, 4], [$s49->queue_sequence, $s199->queue_sequence, $s299->queue_sequence, $s399->queue_sequence]);

        // Switch 49 -> 199 at t0 + 5 days (forfeits 49 without refund, preserves 299 & 399)
        $t1 = $t0->addDays(5);
        $this->lifecycle->switchNow($biz->id, $s199->id, 'OWNER', 'owner-1', 'Need barcode', 'sw-1', $t1);

        $this->assertSame(BusinessSubscription::STATUS_TERMINATED, $s49->fresh()->status);
        $this->assertNull($s49->fresh()->active_business_id);
        $this->assertSame(BusinessSubscription::STATUS_ACTIVE, $s199->fresh()->status);
        $this->assertSame(BusinessSubscription::STATUS_UNUSED, $s299->fresh()->status);
        $this->assertSame(BusinessSubscription::STATUS_UNUSED, $s399->fresh()->status);

        // Switch 199 -> 299 (still preserves 399)
        $t2 = $t1->addDays(2);
        $this->lifecycle->switchNow($biz->id, $s299->id, 'OWNER', 'owner-1', 'Need batches', 'sw-2', $t2);
        $this->assertSame(BusinessSubscription::STATUS_TERMINATED, $s199->fresh()->status);
        $this->assertSame(BusinessSubscription::STATUS_ACTIVE, $s299->fresh()->status);
        $this->assertSame(BusinessSubscription::STATUS_UNUSED, $s399->fresh()->status);

        // Natural expiry of 299 after 30 days activates 399 automatically
        $t3 = $t2->addDays(30);
        $activatedOnExpiry = $this->lifecycle->processNaturalExpiry($biz->id, $t3);
        $this->assertNotNull($activatedOnExpiry);
        $this->assertSame($s399->id, $activatedOnExpiry->id);
        $this->assertSame(BusinessSubscription::STATUS_EXPIRED, $s299->fresh()->status);
        $this->assertSame(BusinessSubscription::STATUS_ACTIVE, $s399->fresh()->status);
        $this->assertSame($t3->toIso8601String(), $s399->fresh()->starts_at->toIso8601String());

        // Immutable queue_sequence never changed across all switches/expiries
        $this->assertSame(1, $s49->fresh()->queue_sequence);
        $this->assertSame(2, $s199->fresh()->queue_sequence);
        $this->assertSame(3, $s299->fresh()->queue_sequence);
        $this->assertSame(4, $s399->fresh()->queue_sequence);

        // Final expiry: zero grace period, all features locked, business preserved
        $t4 = $t3->addDays(30);
        $resolved = $this->entitlements->resolveForBusiness($biz->id, $t4);
        $this->assertFalse($resolved['has_active_subscription']);
        $this->assertSame('EXPIRED', $resolved['status']);
        $this->assertSame([], $resolved['features']);
        $this->assertSame([], $resolved['limits']);
        $this->assertNotNull(Business::query()->find($biz->id));
    }

    public function test_template_edits_do_not_alter_purchased_snapshots_and_overrides_apply_cleanly(): void
    {
        $biz = $this->createBusiness('biz-snap');
        $plan = $this->createPlan('std_249', 24900, ['pos.basic' => true, 'pos.barcode' => true], ['max_outlets' => 2]);
        $t0 = CarbonImmutable::create(2026, 2, 1, 0, 0, 0, 'UTC');

        $this->purchases->purchasePublicPlan($biz->id, $plan->id, 'OWNER', 'owner-1', 'pay-snap', 'RAZORPAY', 'k-snap', $t0);

        // Mutate plan template after purchase
        $plan->update(['price_paise' => 99900, 'plan_version' => 2]);
        $plan->features()->where('feature_key', 'pos.barcode')->update(['is_enabled' => false]);
        $plan->limits()->where('limit_key', 'max_outlets')->update(['limit_value' => 1]);

        $resolved = $this->entitlements->resolveForBusiness($biz->id, $t0->addDay());
        $this->assertTrue($resolved['features']['pos.barcode']);
        $this->assertSame(2, $resolved['limits']['max_outlets']['value']);

        // SuperUser overrides supersede snapshot; global kill-switch overrides active feature
        BusinessFeatureEntitlement::create([
            'business_id' => $biz->id,
            'feature_key' => 'hr.attendance_face',
            'is_enabled' => true,
            'override_reason' => 'Trial unlock',
            'expires_at' => $t0->addDays(10),
            'updated_by' => 'su-1',
        ]);
        BusinessLimitOverride::create([
            'business_id' => $biz->id,
            'limit_key' => 'max_outlets',
            'limit_value' => 4,
            'limit_period' => PlanLimit::PERIOD_TOTAL,
            'override_reason' => 'Extra branches',
            'updated_by' => 'su-1',
        ]);
        DB::table('app_remote_feature_flags')->insert([
            'feature_key' => 'pos.barcode',
            'feature_name' => 'Barcode',
            'category' => 'MODULE',
            'is_enabled' => false,
            'created_at' => $t0,
            'updated_at' => $t0,
        ]);

        $withOverrides = $this->entitlements->resolveForBusiness($biz->id, $t0->addDays(2));
        $this->assertTrue($withOverrides['features']['hr.attendance_face']);
        $this->assertFalse($withOverrides['features']['pos.barcode']);
        $this->assertSame(4, $withOverrides['limits']['max_outlets']['value']);
    }

    public function test_private_plan_ownership_d1_deferred_activation_and_unused_queue_pause_resume(): void
    {
        $bizA = $this->createBusiness('biz-priv-a');
        $bizB = $this->createBusiness('biz-priv-b');
        $publicPlan = $this->createPlan('pub_149', 14900, ['pos.basic' => true], ['max_outlets' => 1]);
        $privatePlanA = $this->createPlan('priv_1200', 120000, ['pos.basic' => true, 'sync.multi_outlet' => true], ['max_outlets' => 10], Plan::VISIBILITY_PRIVATE, $bizA->id);

        // Private plan cannot be assigned to a different business
        try {
            $this->purchases->assignPrivatePlan($bizB->id, $privatePlanA->id, 'su-1');
            $this->fail('Expected PRIVATE_PLAN_MISMATCH.');
        } catch (SubscriptionException $e) {
            $this->assertSame('PRIVATE_PLAN_MISMATCH', $e->errorCode);
        }

        $t0 = CarbonImmutable::create(2026, 3, 1, 0, 0, 0, 'UTC');
        $pub1 = $this->purchases->purchasePublicPlan($bizA->id, $publicPlan->id, 'OWNER', 'owner-a', 'p1', SubscriptionPayment::GATEWAY_PAYTM, 'ka-1', $t0)['subscription'];
        $pub2 = $this->purchases->purchasePublicPlan($bizA->id, $publicPlan->id, 'OWNER', 'owner-a', 'p2', SubscriptionPayment::GATEWAY_RAZORPAY, 'ka-2', $t0->addMinute())['subscription'];

        // Customer cannot select an assigned PENDING_PAYMENT private plan via Switch Now
        $assignedPriv = $this->purchases->assignPrivatePlan($bizA->id, $privatePlanA->id, 'su-1', 'Custom contract', 'priv-assign-1', $t0->addMinutes(2));
        try {
            $this->lifecycle->switchNow($bizA->id, $assignedPriv->id, 'OWNER', 'owner-a');
            $this->fail('Expected PRIVATE_PLAN_SWITCH_PROHIBITED.');
        } catch (SubscriptionException $e) {
            $this->assertSame('PRIVATE_PLAN_SWITCH_PROHIBITED', $e->errorCode);
        }

        // At t0 + 10 days while pub1 is ACTIVE: verifying & authorizing private plan DEFERS activation (D1)
        $tVerify = $t0->addDays(10);
        $privRes = $this->purchases->verifyAndActivatePrivatePlan(
            $bizA->id,
            $privatePlanA->id,
            'su-1',
            'NEFT-9988',
            $assignedPriv->id,
            'Payment verified; schedule after current public plan',
            'priv-pay-1',
            $tVerify
        );
        $privScheduled = $privRes['subscription'];

        // Active pub1 is NOT paused and preserves its full 30-day validity; unused pub2 stays UNUSED until private actually activates
        $this->assertSame(BusinessSubscription::STATUS_SCHEDULED, $privScheduled->status);
        $this->assertNull($privScheduled->active_business_id);
        $this->assertSame(BusinessSubscription::STATUS_ACTIVE, $pub1->fresh()->status);
        $this->assertSame($t0->addDays(30)->toIso8601String(), $pub1->fresh()->expires_at->toIso8601String());
        $this->assertSame(BusinessSubscription::STATUS_UNUSED, $pub2->fresh()->status);
        $this->assertTrue(SubscriptionAuditLog::query()
            ->where('business_subscription_id', $privScheduled->id)
            ->where('event_type', 'PRIVATE_SUBSCRIPTION_SCHEDULED')
            ->exists());

        // When pub1 naturally expires at t0 + 30 days, scheduled private activates AND unused public queue pauses
        $tPub1Exp = $t0->addDays(30);
        $activatedPriv = $this->lifecycle->processNaturalExpiry($bizA->id, $tPub1Exp);
        $this->assertSame($privScheduled->id, $activatedPriv->id);
        $this->assertSame(BusinessSubscription::STATUS_EXPIRED, $pub1->fresh()->status);
        $this->assertSame(BusinessSubscription::STATUS_ACTIVE, $privScheduled->fresh()->status);
        $this->assertSame($tPub1Exp->toIso8601String(), $privScheduled->fresh()->starts_at->toIso8601String());
        $this->assertSame($tPub1Exp->addDays(30)->toIso8601String(), $privScheduled->fresh()->expires_at->toIso8601String());
        $this->assertSame(BusinessSubscription::STATUS_PAUSED, $pub2->fresh()->status);
        $this->assertNull($pub2->fresh()->remaining_seconds_at_pause);

        // Public plan purchased during active private plan enters queue as PAUSED
        $pub3 = $this->purchases->purchasePublicPlan($bizA->id, $publicPlan->id, 'OWNER', 'owner-a', 'p3', SubscriptionPayment::GATEWAY_PAYTM, 'ka-3', $tPub1Exp->addDay())['subscription'];
        $this->assertSame(BusinessSubscription::STATUS_PAUSED, $pub3->status);

        // Switching while private plan is active is prohibited
        try {
            $this->lifecycle->switchNow($bizA->id, $pub2->id, 'OWNER', 'owner-a', null, null, $tPub1Exp->addDays(2));
            $this->fail('Expected PRIVATE_PLAN_SWITCH_PROHIBITED while private active.');
        } catch (SubscriptionException $e) {
            $this->assertSame('PRIVATE_PLAN_SWITCH_PROHIBITED', $e->errorCode);
        }

        // When private plan expires at tPub1Exp + 30 days, paused public queue resumes and pub2 activates cleanly; queue_sequence unchanged
        $tPrivExp = $tPub1Exp->addDays(30);
        $resumed = $this->lifecycle->processNaturalExpiry($bizA->id, $tPrivExp);
        $this->assertSame($pub2->id, $resumed->id);
        $this->assertSame(BusinessSubscription::STATUS_EXPIRED, $privScheduled->fresh()->status);
        $this->assertSame(BusinessSubscription::STATUS_ACTIVE, $pub2->fresh()->status);
        $this->assertSame($tPrivExp->toIso8601String(), $pub2->fresh()->starts_at->toIso8601String());
        $this->assertSame(BusinessSubscription::STATUS_UNUSED, $pub3->fresh()->status);
        $this->assertSame([1, 2, 3, 4], [
            $pub1->fresh()->queue_sequence,
            $pub2->fresh()->queue_sequence,
            $assignedPriv->fresh()->queue_sequence,
            $pub3->fresh()->queue_sequence,
        ]);

        // After pub2 expires, pub3 activates automatically
        $nextAfterPub2 = $this->lifecycle->processNaturalExpiry($bizA->id, $tPrivExp->addDays(30));
        $this->assertSame($pub3->id, $nextAfterPub2->id);
        $this->assertSame(BusinessSubscription::STATUS_ACTIVE, $pub3->fresh()->status);
    }

    public function test_private_manual_payment_reference_and_idempotency_rules(): void
    {
        $bizA = $this->createBusiness('biz-private-ref-a');
        $bizB = $this->createBusiness('biz-private-ref-b');
        $privatePlanA = $this->createPlan(
            'priv_ref_a',
            120000,
            ['pos.basic' => true],
            ['max_outlets' => 5],
            Plan::VISIBILITY_PRIVATE,
            $bizA->id,
        );
        $privatePlanB = $this->createPlan(
            'priv_ref_b',
            130000,
            ['pos.basic' => true],
            ['max_outlets' => 5],
            Plan::VISIBILITY_PRIVATE,
            $bizB->id,
        );
        $t0 = CarbonImmutable::create(2026, 4, 1, 0, 0, 0, 'UTC');

        $first = $this->purchases->verifyAndActivatePrivatePlan(
            $bizA->id,
            $privatePlanA->id,
            'su-1',
            'BANK-PRIVATE-REF-1',
            null,
            'Initial verified payment',
            'private-ref-key-1',
            $t0,
        );
        $this->assertSame(SubscriptionPayment::STATUS_VERIFIED, $first['payment']->status);

        $sameKeyReplay = $this->purchases->verifyAndActivatePrivatePlan(
            $bizA->id,
            $privatePlanA->id,
            'su-1',
            'BANK-PRIVATE-REF-1',
            (string) $first['subscription']->id,
            'Replay',
            'private-ref-key-1',
            $t0->addMinute(),
        );
        $this->assertSame((string) $first['payment']->id, (string) $sameKeyReplay['payment']->id);
        $this->assertSame(
            1,
            SubscriptionPayment::where('business_id', $bizA->id)
                ->where('payment_reference', 'BANK-PRIVATE-REF-1')
                ->count(),
        );

        try {
            $this->purchases->verifyAndActivatePrivatePlan(
                $bizA->id,
                $privatePlanA->id,
                'su-1',
                'BANK-PRIVATE-REF-1',
                (string) $first['subscription']->id,
                'Duplicate without replay key',
                null,
                $t0->addMinutes(2),
            );
            $this->fail('Expected DUPLICATE_PRIVATE_PAYMENT_REFERENCE.');
        } catch (SubscriptionException $e) {
            $this->assertSame('DUPLICATE_PRIVATE_PAYMENT_REFERENCE', $e->errorCode);
        }

        try {
            $this->purchases->verifyAndActivatePrivatePlan(
                $bizA->id,
                $privatePlanA->id,
                'su-1',
                'DIFFERENT-PRIVATE-REF',
                (string) $first['subscription']->id,
                'Conflict',
                'private-ref-key-1',
                $t0->addMinutes(3),
            );
            $this->fail('Expected IDEMPOTENCY_REFERENCE_CONFLICT.');
        } catch (SubscriptionException $e) {
            $this->assertSame('IDEMPOTENCY_REFERENCE_CONFLICT', $e->errorCode);
        }

        $verifiedPaymentCountBeforeUnusedKey = SubscriptionPayment::query()
            ->where('business_id', $bizA->id)
            ->where('gateway_provider', 'SUPERUSER_MANUAL')
            ->where('status', SubscriptionPayment::STATUS_VERIFIED)
            ->count();
        $subscriptionStatusBeforeUnusedKey = $first['subscription']->fresh()->status;

        try {
            $this->purchases->verifyAndActivatePrivatePlan(
                $bizA->id,
                $privatePlanA->id,
                'su-1',
                'BANK-PRIVATE-REF-1',
                (string) $first['subscription']->id,
                'Duplicate reference with previously unused key',
                'private-ref-unused-key',
                $t0->addMinutes(4),
            );
            $this->fail('Expected DUPLICATE_PRIVATE_PAYMENT_REFERENCE.');
        } catch (SubscriptionException $e) {
            $this->assertSame('DUPLICATE_PRIVATE_PAYMENT_REFERENCE', $e->errorCode);
        }

        $this->assertSame(
            $verifiedPaymentCountBeforeUnusedKey,
            SubscriptionPayment::query()
                ->where('business_id', $bizA->id)
                ->where('gateway_provider', 'SUPERUSER_MANUAL')
                ->where('status', SubscriptionPayment::STATUS_VERIFIED)
                ->count(),
        );
        $this->assertSame($subscriptionStatusBeforeUnusedKey, $first['subscription']->fresh()->status);

        try {
            $this->purchases->verifyAndActivatePrivatePlan(
                $bizB->id,
                $privatePlanB->id,
                'su-1',
                'BANK-PRIVATE-REF-1',
                null,
                'Cross-business reuse must be rejected',
                'private-ref-key-b',
                $t0->addMinutes(5),
            );
            $this->fail('Expected DUPLICATE_PRIVATE_PAYMENT_REFERENCE across businesses.');
        } catch (SubscriptionException $e) {
            $this->assertSame('DUPLICATE_PRIVATE_PAYMENT_REFERENCE', $e->errorCode);
            $this->assertSame(409, $e->statusCode);
        }

        $this->assertSame(0, SubscriptionPayment::where('business_id', $bizB->id)->count());

        // Transition original private payment through REFUND_REQUESTED -> REFUND_PROCESSING -> REFUNDED
        $this->lifecycle->cancelSubscription($bizA->id, (string) $first['subscription']->id, 'su-1', 'Cancelled for refund check', $t0->addMinutes(6));
        $this->lifecycle->requestRefund($bizA->id, (string) $first['payment']->id, 'su-1', 'Refund requested', $t0->addMinutes(7));

        foreach (['refund_requested', 'refund_processing', 'refunded'] as $step => $label) {
            if ($label === 'refund_processing') {
                $this->lifecycle->markRefundProcessing($bizA->id, (string) $first['payment']->id, 'SUPERUSER', 'su-1', 'MAN-RFND-1', 'Processing', $t0->addMinutes(8));
            } elseif ($label === 'refunded') {
                $this->lifecycle->confirmRefund($bizA->id, (string) $first['payment']->id, 'SUPERUSER', 'su-1', 'MAN-RFND-1', 'Confirmed', $t0->addMinutes(9));
            }

            try {
                $this->purchases->verifyAndActivatePrivatePlan(
                    $bizB->id,
                    $privatePlanB->id,
                    'su-1',
                    'BANK-PRIVATE-REF-1',
                    null,
                    "Reuse during {$label}",
                    "private-ref-reuse-{$step}",
                    $t0->addMinutes(10 + $step),
                );
                $this->fail("Expected DUPLICATE_PRIVATE_PAYMENT_REFERENCE during {$label}.");
            } catch (SubscriptionException $e) {
                $this->assertSame('DUPLICATE_PRIVATE_PAYMENT_REFERENCE', $e->errorCode);
            }
        }
    }

    public function test_private_queue_resume_requires_exact_owner_pointer(): void
    {
        $biz = $this->createBusiness('biz-private-owner-resume');
        $publicPlan = $this->createPlan('pub-owner-resume', 14900);
        $privatePlanA = $this->createPlan(
            'priv-owner-a',
            120000,
            ['pos.basic' => true],
            ['max_outlets' => 5],
            Plan::VISIBILITY_PRIVATE,
            $biz->id,
        );
        $privatePlanB = $this->createPlan(
            'priv-owner-b',
            130000,
            ['pos.basic' => true],
            ['max_outlets' => 5],
            Plan::VISIBILITY_PRIVATE,
            $biz->id,
        );
        $t0 = CarbonImmutable::create(2026, 5, 1, 0, 0, 0, 'UTC');

        $privateA = $this->purchases->assignPrivatePlan(
            $biz->id,
            $privatePlanA->id,
            'su-1',
            'Private A',
            'owner-a-assign',
            $t0,
        );
        $privateB = $this->purchases->assignPrivatePlan(
            $biz->id,
            $privatePlanB->id,
            'su-1',
            'Private B',
            'owner-b-assign',
            $t0,
        );

        $pausedOwnedA = $this->purchases->purchasePublicPlan(
            $biz->id,
            $publicPlan->id,
            'OWNER',
            'owner-1',
            'owned-a',
            SubscriptionPayment::GATEWAY_PAYTM,
            'owned-a-key',
            $t0,
        )['subscription'];
        $pausedOwnedA->status = BusinessSubscription::STATUS_PAUSED;
        $pausedOwnedA->active_business_id = null;
        $pausedOwnedA->paused_by_subscription_id = (string) $privateA->id;
        $pausedOwnedA->save();

        $pausedOwnedB = $this->purchases->purchasePublicPlan(
            $biz->id,
            $publicPlan->id,
            'OWNER',
            'owner-1',
            'owned-b',
            SubscriptionPayment::GATEWAY_RAZORPAY,
            'owned-b-key',
            $t0,
        )['subscription'];
        $pausedOwnedB->status = BusinessSubscription::STATUS_PAUSED;
        $pausedOwnedB->active_business_id = null;
        $pausedOwnedB->paused_by_subscription_id = (string) $privateB->id;
        $pausedOwnedB->save();

        $pausedNull = $this->purchases->purchasePublicPlan(
            $biz->id,
            $publicPlan->id,
            'OWNER',
            'owner-1',
            'owned-null',
            SubscriptionPayment::GATEWAY_PAYTM,
            'owned-null-key',
            $t0,
        )['subscription'];
        $pausedNull->status = BusinessSubscription::STATUS_PAUSED;
        $pausedNull->active_business_id = null;
        $pausedNull->paused_by_subscription_id = null;
        $pausedNull->save();

        $privateA->status = BusinessSubscription::STATUS_ACTIVE;
        $privateA->starts_at = $t0;
        $privateA->expires_at = $t0->addDays(30);
        $privateA->save();

        $this->lifecycle->cancelSubscription(
            $biz->id,
            (string) $privateA->id,
            'su-1',
            'Ownership regression cancellation',
            $t0,
        );

        $this->assertSame(BusinessSubscription::STATUS_ACTIVE, $pausedOwnedA->fresh()->status);
        $this->assertSame(BusinessSubscription::STATUS_PAUSED, $pausedOwnedB->fresh()->status);
        $this->assertSame(BusinessSubscription::STATUS_PAUSED, $pausedNull->fresh()->status);
    }

    public function test_natural_private_expiry_resumes_only_matching_owner_and_activates_once(): void
    {
        $biz = $this->createBusiness('biz-natural-owner-resume');
        $publicPlan = $this->createPlan('pub-natural-owner-resume', 14900);
        $privatePlanA = $this->createPlan(
            'priv-natural-owner-a',
            120000,
            ['pos.basic' => true],
            ['max_outlets' => 5],
            Plan::VISIBILITY_PRIVATE,
            $biz->id,
        );
        $privatePlanB = $this->createPlan(
            'priv-natural-owner-b',
            130000,
            ['pos.basic' => true],
            ['max_outlets' => 5],
            Plan::VISIBILITY_PRIVATE,
            $biz->id,
        );
        $t0 = CarbonImmutable::create(2026, 6, 1, 0, 0, 0, 'UTC');

        $privateA = $this->purchases->assignPrivatePlan(
            $biz->id,
            $privatePlanA->id,
            'su-1',
            'Private A',
            'natural-owner-a',
            $t0,
        );
        $privateB = $this->purchases->assignPrivatePlan(
            $biz->id,
            $privatePlanB->id,
            'su-1',
            'Private B',
            'natural-owner-b',
            $t0,
        );

        $pausedOwnedA = $this->purchases->purchasePublicPlan(
            $biz->id,
            $publicPlan->id,
            'OWNER',
            'owner-1',
            'natural-owned-a',
            SubscriptionPayment::GATEWAY_PAYTM,
            'natural-owned-a-key',
            $t0,
        )['subscription'];
        $pausedOwnedB = $this->purchases->purchasePublicPlan(
            $biz->id,
            $publicPlan->id,
            'OWNER',
            'owner-1',
            'natural-owned-b',
            SubscriptionPayment::GATEWAY_RAZORPAY,
            'natural-owned-b-key',
            $t0,
        )['subscription'];
        $pausedNull = $this->purchases->purchasePublicPlan(
            $biz->id,
            $publicPlan->id,
            'OWNER',
            'owner-1',
            'natural-owned-null',
            SubscriptionPayment::GATEWAY_PAYTM,
            'natural-owned-null-key',
            $t0,
        )['subscription'];

        $pausedOwnedA->status = BusinessSubscription::STATUS_PAUSED;
        $pausedOwnedA->active_business_id = null;
        $pausedOwnedA->paused_by_subscription_id = (string) $privateA->id;
        $pausedOwnedA->save();

        $pausedOwnedB->status = BusinessSubscription::STATUS_PAUSED;
        $pausedOwnedB->active_business_id = null;
        $pausedOwnedB->paused_by_subscription_id = (string) $privateB->id;
        $pausedOwnedB->save();

        $pausedNull->status = BusinessSubscription::STATUS_PAUSED;
        $pausedNull->active_business_id = null;
        $pausedNull->paused_by_subscription_id = null;
        $pausedNull->save();

        $privateA->status = BusinessSubscription::STATUS_ACTIVE;
        $privateA->starts_at = $t0;
        $privateA->expires_at = $t0->addDays(30);
        $privateA->syncActiveSlot();
        $privateA->save();

        $tExpiry = $t0->addDays(30);
        $resumeAuditCountBefore = SubscriptionAuditLog::query()
            ->where('business_id', $biz->id)
            ->where('event_type', 'PUBLIC_QUEUE_ITEM_RESUMED')
            ->count();
        $activationAuditCountBefore = SubscriptionAuditLog::query()
            ->where('business_id', $biz->id)
            ->where('event_type', 'SUBSCRIPTION_AUTO_ACTIVATED_ON_EXPIRY')
            ->count();

        $resumed = $this->lifecycle->processNaturalExpiry($biz->id, $tExpiry);

        $this->assertSame(BusinessSubscription::STATUS_EXPIRED, $privateA->fresh()->status);
        $this->assertSame($pausedOwnedA->id, $resumed?->id);
        $this->assertSame(BusinessSubscription::STATUS_ACTIVE, $pausedOwnedA->fresh()->status);
        $this->assertSame(BusinessSubscription::STATUS_PAUSED, $pausedOwnedB->fresh()->status);
        $this->assertSame(BusinessSubscription::STATUS_PAUSED, $pausedNull->fresh()->status);
        $this->assertSame($tExpiry->toIso8601String(), $pausedOwnedA->fresh()->starts_at->toIso8601String());
        $this->assertSame($tExpiry->addDays(30)->toIso8601String(), $pausedOwnedA->fresh()->expires_at->toIso8601String());
        $this->assertSame(
            $resumeAuditCountBefore + 1,
            SubscriptionAuditLog::query()
                ->where('business_id', $biz->id)
                ->where('event_type', 'PUBLIC_QUEUE_ITEM_RESUMED')
                ->count(),
        );
        $this->assertSame(
            $activationAuditCountBefore + 1,
            SubscriptionAuditLog::query()
                ->where('business_id', $biz->id)
                ->where('event_type', 'SUBSCRIPTION_AUTO_ACTIVATED_ON_EXPIRY')
                ->count(),
        );
    }

    public function test_immediate_private_activation_when_public_plan_already_expired(): void
    {
        $biz = $this->createBusiness('biz-priv-imm');
        $pubPlan = $this->createPlan('pub_79', 7900);
        $privPlan = $this->createPlan('priv_999', 99900, ['pos.basic' => true], ['max_outlets' => 5], Plan::VISIBILITY_PRIVATE, $biz->id);
        $t0 = CarbonImmutable::create(2026, 3, 1, 0, 0, 0, 'UTC');

        $pub1 = $this->purchases->purchasePublicPlan($biz->id, $pubPlan->id, 'OWNER', 'owner-1', 'p-imm-1', SubscriptionPayment::GATEWAY_PAYTM, 'imm-1', $t0)['subscription'];

        // After pub1 expires (t0 + 31 days), no public plan is active -> private activates immediately
        $tAfterExp = $t0->addDays(31);
        $privRes = $this->purchases->verifyAndActivatePrivatePlan(
            $biz->id,
            $privPlan->id,
            'su-1',
            'NEFT-IMM',
            null,
            'Immediate activation after expiry',
            'imm-priv-1',
            $tAfterExp
        );

        $this->assertSame(BusinessSubscription::STATUS_EXPIRED, $pub1->fresh()->status);
        $this->assertSame(BusinessSubscription::STATUS_ACTIVE, $privRes['subscription']->status);
        $this->assertSame($tAfterExp->toIso8601String(), $privRes['subscription']->starts_at->toIso8601String());
    }

    public function test_d4_separated_cancellation_refund_workflow_and_gateway_independence(): void
    {
        $biz = $this->createBusiness('biz-d4');
        $plan = $this->createPlan('p249', 24900);
        $t0 = CarbonImmutable::create(2026, 4, 1, 0, 0, 0, 'UTC');

        $initiated = $this->purchases->initiatePublicPurchase($biz->id, $plan->id, 'OWNER', 'owner-1', SubscriptionPayment::GATEWAY_PAYTM, 'fail-idem-1', 'ptm_order_1', null, $t0);
        $this->assertSame(SubscriptionPayment::GATEWAY_PAYTM, $initiated->gateway_provider);
        $this->assertSame('ptm_order_1', $initiated->payment_reference);

        $failed = $this->purchases->recordPaymentFailure($biz->id, $initiated->id, 'Insufficient funds', 'GATEWAY', 'paytm', 'ptm_fail_1', $t0->addMinute());
        $this->assertSame(SubscriptionPayment::STATUS_FAILED, $failed->status);
        $this->assertNull($failed->business_subscription_id);
        $this->assertSame(0, BusinessSubscription::query()->where('business_id', $biz->id)->count());

        // Attempting to verify a failed payment throws and creates no entitlement
        try {
            $this->purchases->verifyPaymentAndCreateEntitlement($biz->id, $failed->id, 'OWNER', 'owner-1', 'pay_after_fail');
            $this->fail('Expected INVALID_TRANSITION.');
        } catch (SubscriptionException $e) {
            $this->assertSame('INVALID_TRANSITION', $e->errorCode);
        }

        // Purchase two plans using Razorpay fallback and Paytm primary
        $this->purchases->purchasePublicPlan($biz->id, $plan->id, 'OWNER', 'owner-1', 'ptm_ok_1', SubscriptionPayment::GATEWAY_PAYTM, 'ok-idem-1', $t0->addMinutes(2));
        $unusedQueued = $this->purchases->purchasePublicPlan($biz->id, $plan->id, 'OWNER', 'owner-1', 'rzp_ok_2', SubscriptionPayment::GATEWAY_RAZORPAY, 'ok-idem-2', $t0->addMinutes(3))['subscription'];
        $payment = $unusedQueued->payments()->firstOrFail();
        $this->assertSame(SubscriptionPayment::GATEWAY_RAZORPAY, $payment->gateway_provider);

        // Step 1: Administrative cancellation does NOT automatically mark payment REFUNDED
        $cancelled = $this->lifecycle->cancelSubscription($biz->id, $unusedQueued->id, 'su-admin-1', 'Duplicate accidental purchase', $t0->addHours(1));
        $this->assertSame(BusinessSubscription::STATUS_CANCELLED, $cancelled->status);
        $this->assertSame(SubscriptionPayment::STATUS_VERIFIED, $payment->fresh()->status);
        $this->assertNull($payment->fresh()->refunded_at);

        // Direct refund confirmation before refund request must be rejected
        try {
            $this->lifecycle->confirmRefund($biz->id, $payment->id, 'GATEWAY', 'razorpay', 'rfnd_premature');
            $this->fail('Expected INVALID_TRANSITION before requestRefund.');
        } catch (SubscriptionException $e) {
            $this->assertSame('INVALID_TRANSITION', $e->errorCode);
        }

        // Step 2 -> 3 -> 4: Request -> Processing -> Verified Refund Confirmation
        $requested = $this->lifecycle->requestRefund($biz->id, $payment->id, 'su-admin-1', 'Customer refund approved', $t0->addHours(2));
        $this->assertSame(SubscriptionPayment::STATUS_REFUND_REQUESTED, $requested->status);

        $processing = $this->lifecycle->markRefundProcessing($biz->id, $payment->id, 'GATEWAY', 'razorpay', 'rfnd_pending_99', 'Initiated at Razorpay', $t0->addHours(3));
        $this->assertSame(SubscriptionPayment::STATUS_REFUND_PROCESSING, $processing->status);
        $this->assertNull($processing->refunded_at);

        $confirmed = $this->lifecycle->confirmRefund($biz->id, $payment->id, 'GATEWAY', 'razorpay', 'rfnd_settled_99', 'Gateway refund settled', $t0->addHours(4));
        $this->assertSame(SubscriptionPayment::STATUS_REFUNDED, $confirmed->status);
        $this->assertSame('rfnd_settled_99', $confirmed->refund_reference);
        $this->assertNotNull($confirmed->refunded_at);

        $eventStatuses = SubscriptionPaymentEvent::query()
            ->where('payment_id', $payment->id)
            ->orderBy('id')
            ->pluck('to_status')
            ->all();
        $this->assertSame([
            SubscriptionPayment::STATUS_INITIATED,
            SubscriptionPayment::STATUS_VERIFIED,
            SubscriptionPayment::STATUS_REFUND_REQUESTED,
            SubscriptionPayment::STATUS_REFUND_PROCESSING,
            SubscriptionPayment::STATUS_REFUNDED,
        ], $eventStatuses);
    }

    public function test_refund_reference_uniqueness_and_conflict_rules(): void
    {
        $bizA = $this->createBusiness('biz-rfnd-a');
        $bizB = $this->createBusiness('biz-rfnd-b');
        $plan = $this->createPlan('p249_rfnd', 24900);
        $t0 = CarbonImmutable::create(2026, 4, 2, 0, 0, 0, 'UTC');

        $subA = $this->purchases->purchasePublicPlan($bizA->id, $plan->id, 'OWNER', 'owner-a', 'rzp_ok_rfnd_a', SubscriptionPayment::GATEWAY_RAZORPAY, 'rfnd-idem-a', $t0);
        $payA = $subA['payment'];
        $this->lifecycle->cancelSubscription($bizA->id, (string) $subA['subscription']->id, 'su-1', 'Cancel A', $t0->addMinutes(5));
        $this->lifecycle->requestRefund($bizA->id, (string) $payA->id, 'su-1', 'Request A', $t0->addMinutes(6));
        $confirmedA = $this->lifecycle->confirmRefund($bizA->id, (string) $payA->id, 'GATEWAY', 'razorpay', 'rfnd_shared_gw_1', 'Settled A', $t0->addMinutes(7));
        $this->assertSame(SubscriptionPayment::STATUS_REFUNDED, $confirmedA->status);

        // Same payment + same refund reference remains idempotent
        $idempotentReplay = $this->lifecycle->confirmRefund($bizA->id, (string) $payA->id, 'GATEWAY', 'razorpay', 'rfnd_shared_gw_1', 'Replay A', $t0->addMinutes(8));
        $this->assertSame((string) $payA->id, (string) $idempotentReplay->id);

        // Same payment + conflicting refund reference is rejected
        try {
            $this->lifecycle->confirmRefund($bizA->id, (string) $payA->id, 'GATEWAY', 'razorpay', 'rfnd_different_gw_1', 'Conflict A', $t0->addMinutes(9));
            $this->fail('Expected REFUND_REFERENCE_CONFLICT.');
        } catch (SubscriptionException $e) {
            $this->assertSame('REFUND_REFERENCE_CONFLICT', $e->errorCode);
            $this->assertSame(409, $e->statusCode);
        }

        // Cross-business second RAZORPAY payment cannot reuse rfnd_shared_gw_1
        $subB = $this->purchases->purchasePublicPlan($bizB->id, $plan->id, 'OWNER', 'owner-b', 'rzp_ok_rfnd_b', SubscriptionPayment::GATEWAY_RAZORPAY, 'rfnd-idem-b', $t0->addMinutes(10));
        $payB = $subB['payment'];
        $this->lifecycle->cancelSubscription($bizB->id, (string) $subB['subscription']->id, 'su-1', 'Cancel B', $t0->addMinutes(11));
        $this->lifecycle->requestRefund($bizB->id, (string) $payB->id, 'su-1', 'Request B', $t0->addMinutes(12));

        try {
            $this->lifecycle->markRefundProcessing($bizB->id, (string) $payB->id, 'GATEWAY', 'razorpay', 'rfnd_shared_gw_1', 'Processing dup', $t0->addMinutes(13));
            $this->fail('Expected DUPLICATE_REFUND_REFERENCE during markRefundProcessing.');
        } catch (SubscriptionException $e) {
            $this->assertSame('DUPLICATE_REFUND_REFERENCE', $e->errorCode);
            $this->assertSame(409, $e->statusCode);
        }

        try {
            $this->lifecycle->confirmRefund($bizB->id, (string) $payB->id, 'GATEWAY', 'razorpay', 'rfnd_shared_gw_1', 'Confirm dup', $t0->addMinutes(14));
            $this->fail('Expected DUPLICATE_REFUND_REFERENCE during confirmRefund.');
        } catch (SubscriptionException $e) {
            $this->assertSame('DUPLICATE_REFUND_REFERENCE', $e->errorCode);
            $this->assertSame(409, $e->statusCode);
        }
        $this->assertSame(SubscriptionPayment::STATUS_REFUND_REQUESTED, $payB->fresh()->status);

        // Distinct gateway provider namespace (PAYTM) may still use its own refund reference independently
        $subPaytm = $this->purchases->purchasePublicPlan($bizB->id, $plan->id, 'OWNER', 'owner-b', 'ptm_ok_rfnd_b', SubscriptionPayment::GATEWAY_PAYTM, 'rfnd-idem-ptm', $t0->addMinutes(15));
        $payPaytm = $subPaytm['payment'];
        $this->lifecycle->cancelSubscription($bizB->id, (string) $subPaytm['subscription']->id, 'su-1', 'Cancel Paytm', $t0->addMinutes(16));
        $this->lifecycle->requestRefund($bizB->id, (string) $payPaytm->id, 'su-1', 'Request Paytm', $t0->addMinutes(17));
        $confirmedPaytm = $this->lifecycle->confirmRefund($bizB->id, (string) $payPaytm->id, 'GATEWAY', 'paytm', 'rfnd_shared_gw_1', 'Settled Paytm', $t0->addMinutes(18));
        $this->assertSame(SubscriptionPayment::STATUS_REFUNDED, $confirmedPaytm->status);
    }

    public function test_concurrency_simulation_idempotency_and_mid_transaction_rollback(): void
    {
        $biz = $this->createBusiness('biz-conc');
        $planA = $this->createPlan('c_a', 7900);
        $planB = $this->createPlan('c_b', 14900);
        $t0 = CarbonImmutable::create(2026, 5, 1, 0, 0, 0, 'UTC');

        // 1. Concurrent purchase requests (distinct keys allocate monotonic queue_sequence; duplicate idempotency key replays)
        $r1 = $this->purchases->purchasePublicPlan($biz->id, $planA->id, 'OWNER', 'owner-1', 'p-1', 'RAZORPAY', 'buy-1', $t0);
        $r1Dup = $this->purchases->purchasePublicPlan($biz->id, $planA->id, 'OWNER', 'owner-1', 'p-1', 'RAZORPAY', 'buy-1', $t0);
        $r2 = $this->purchases->purchasePublicPlan($biz->id, $planB->id, 'OWNER', 'owner-1', 'p-2', 'RAZORPAY', 'buy-2', $t0->addSecond());

        $this->assertSame($r1['subscription']->id, $r1Dup['subscription']->id);
        $this->assertSame(1, $r1['subscription']->queue_sequence);
        $this->assertSame(2, $r2['subscription']->queue_sequence);
        $this->assertSame(2, BusinessSubscription::query()->where('business_id', $biz->id)->count());

        // 2. Concurrent payment verification callbacks on same initiated payment
        $initPay = $this->purchases->initiatePublicPurchase($biz->id, $planB->id, 'OWNER', 'owner-1', SubscriptionPayment::GATEWAY_RAZORPAY, 'cb-idem', null, null, $t0->addSeconds(5));
        $v1 = $this->purchases->verifyPaymentAndCreateEntitlement($biz->id, $initPay->id, 'OWNER', 'owner-1', 'rzp-cb-1', $t0->addSeconds(6));
        $v2 = $this->purchases->verifyPaymentAndCreateEntitlement($biz->id, $initPay->id, 'OWNER', 'owner-1', 'rzp-cb-1', $t0->addSeconds(7));

        $this->assertSame($v1['subscription']->id, $v2['subscription']->id);
        $this->assertSame(1, SubscriptionPaymentEvent::query()->where('payment_id', $initPay->id)->where('to_status', SubscriptionPayment::STATUS_VERIFIED)->count());

        // 3. Two simultaneous Switch Now / activation attempts on the same queued subscription
        $s2 = $r2['subscription'];
        $s3 = $v1['subscription'];
        $sw1 = $this->lifecycle->switchNow($biz->id, $s2->id, 'OWNER', 'owner-1', 'Switch race', 'race-key-1', $t0->addDay());
        $sw1Idem = $this->lifecycle->switchNow($biz->id, $s2->id, 'OWNER', 'owner-1', 'Switch race', 'race-key-1', $t0->addDay());
        $this->assertSame($sw1->id, $sw1Idem->id);

        try {
            $this->lifecycle->switchNow($biz->id, $s2->id, 'OWNER', 'owner-1', 'Second worker', 'race-key-2', $t0->addDay());
            $this->fail('Expected second worker targeting already-activated subscription to fail.');
        } catch (SubscriptionException $e) {
            $this->assertSame('SUBSCRIPTION_NOT_ELIGIBLE', $e->errorCode);
        }

        // 4. Repeated natural expiry execution activates next queued plan (s3) exactly once
        $tExp = $t0->addDay()->addDays(30);
        $e1 = $this->lifecycle->processNaturalExpiry($biz->id, $tExp);
        $e2 = $this->lifecycle->processNaturalExpiry($biz->id, $tExp->addSeconds(5));
        $e3 = $this->lifecycle->processNaturalExpiry($biz->id, $tExp->addMinutes(10));

        $this->assertSame($s3->id, $e1->id);
        $this->assertSame($s3->id, $e2->id);
        $this->assertSame($s3->id, $e3->id);
        $this->assertSame(1, SubscriptionAuditLog::query()->where('business_subscription_id', $s3->id)->where('event_type', 'SUBSCRIPTION_AUTO_ACTIVATED_ON_EXPIRY')->count());

        // 5. Failure midway through a transition rolls back all associated writes atomically
        $s4 = $this->purchases->purchasePublicPlan($biz->id, $planA->id, 'OWNER', 'owner-1', 'p-4', 'RAZORPAY', 'buy-4', $tExp->addDay())['subscription'];
        $auditCountBefore = SubscriptionAuditLog::query()->count();

        $simulateCrash = true;
        SubscriptionAuditLog::creating(function (SubscriptionAuditLog $log) use (&$simulateCrash): void {
            if ($simulateCrash && $log->event_type === 'SUBSCRIPTION_SWITCHED') {
                throw new RuntimeException('Simulated mid-transition crash');
            }
        });

        try {
            $this->lifecycle->switchNow($biz->id, $s4->id, 'OWNER', 'owner-1', 'Will fail mid-way', 'rollback-key', $tExp->addDays(2));
            $this->fail('Expected simulated crash.');
        } catch (RuntimeException $e) {
            $this->assertSame('Simulated mid-transition crash', $e->getMessage());
        } finally {
            $simulateCrash = false;
        }

        $this->assertSame(BusinessSubscription::STATUS_ACTIVE, $s3->fresh()->status);
        $this->assertSame($biz->id, $s3->fresh()->active_business_id);
        $this->assertSame(BusinessSubscription::STATUS_UNUSED, $s4->fresh()->status);
        $this->assertSame($auditCountBefore, SubscriptionAuditLog::query()->count());
    }

    public function test_append_only_ledger_exposes_no_mutation_methods_and_rejects_model_mutations(): void
    {
        $methods = collect((new ReflectionClass(SubscriptionLedgerService::class))->getMethods())
            ->map(fn ($m): string => $m->getName())
            ->all();

        foreach ($methods as $method) {
            $this->assertFalse(str_contains(strtolower($method), 'update'), "Ledger method '{$method}' must not expose updates.");
            $this->assertFalse(str_contains(strtolower($method), 'delete'), "Ledger method '{$method}' must not expose deletes.");
        }

        $biz = $this->createBusiness('biz-app');
        $plan = $this->createPlan('app_79', 7900);
        $res = $this->purchases->purchasePublicPlan($biz->id, $plan->id, 'OWNER', 'owner-1', 'p-app', 'RAZORPAY', 'app-1');

        $event = SubscriptionPaymentEvent::query()->where('payment_id', $res['payment']->id)->firstOrFail();
        $audit = SubscriptionAuditLog::query()->where('business_id', $biz->id)->firstOrFail();

        foreach ([$event, $audit] as $record) {
            try {
                $record->update(['reason' => 'modified']);
                $this->fail('Expected LogicException on update.');
            } catch (LogicException $e) {
                $this->assertStringContainsString('append-only', $e->getMessage());
            }

            try {
                $record->delete();
                $this->fail('Expected LogicException on delete.');
            } catch (LogicException $e) {
                $this->assertStringContainsString('append-only', $e->getMessage());
            }
        }
    }

    public function test_lifecycle_transitions_and_suspension_transactionally_invalidate_active_licenses(): void
    {
        $kp = sodium_crypto_sign_keypair();
        $priv = base64_encode(sodium_crypto_sign_secretkey($kp));
        $pub = base64_encode(sodium_crypto_sign_publickey($kp));
        config([
            'subscription.signing.active_key_id' => 'lc-key-1',
            'subscription.signing.active_private_key' => $priv,
            'subscription.signing.private_keys' => json_encode(['lc-key-1' => $priv]),
        ]);
        app(Ed25519KeyManager::class)->registerPublicKey('lc-key-1', $pub, true, null, 'TEST', 'Init');

        $biz = $this->createBusiness('biz-lic-trans');
        $plan1 = $this->createPlan('lic_p1', 10000, ['pos.basic' => true], ['max_outlets' => 1], Plan::VISIBILITY_PUBLIC, null, 3600);
        $plan2 = $this->createPlan('lic_p2', 20000, ['pos.basic' => true], ['max_outlets' => 2], Plan::VISIBILITY_PUBLIC, null, 3600);

        $t0 = CarbonImmutable::parse('2026-12-10T00:00:00Z');
        $s1 = $this->purchases->purchasePublicPlan($biz->id, $plan1->id, 'OWNER', 'owner-1', 'p1', 'PAYTM', 'lic-1', $t0)['subscription'];
        $s2 = $this->purchases->purchasePublicPlan($biz->id, $plan2->id, 'OWNER', 'owner-1', 'p2', 'PAYTM', 'lic-2', $t0)['subscription'];

        $licService = app(SubscriptionLicenseService::class);
        $tok1 = $licService->issueForBusiness($biz->id, 'CUSTOMER', 'owner-1', 'issue-1', $t0->addSeconds(10));
        $this->assertNull($tok1->fresh()->revoked_at);

        // Switch Now revokes tok1 in the same transaction
        $this->lifecycle->switchNow($biz->id, $s2->id, 'OWNER', 'owner-1', 'Upgrade', 'sw-lic-1', $t0->addSeconds(20));
        $this->assertNotNull($tok1->fresh()->revoked_at);

        // Suspend active s2 -> revokes tok2; restore before expiry -> restores s2 active
        $tok2 = $licService->issueForBusiness($biz->id, 'CUSTOMER', 'owner-1', 'issue-2', $t0->addSeconds(30));
        $this->lifecycle->suspendSubscription($biz->id, 'admin-1', 'Fraud review', $t0->addSeconds(40));
        $this->assertNotNull($tok2->fresh()->revoked_at);
        $this->assertSame(BusinessSubscription::STATUS_SUSPENDED, $s2->fresh()->status);

        $restored = $this->lifecycle->restoreSubscription($biz->id, 'admin-1', 'Cleared', $t0->addSeconds(50));
        $this->assertSame(BusinessSubscription::STATUS_ACTIVE, $restored?->status);

        // Re-issue tok3, suspend again, restore AFTER expires_at -> real elapsed time marks EXPIRED and revokes tok3
        $tok3 = $licService->issueForBusiness($biz->id, 'CUSTOMER', 'owner-1', 'issue-3', $t0->addSeconds(60));
        $this->lifecycle->suspendSubscription($biz->id, 'admin-1', 'Billing hold', $t0->addSeconds(70));
        $this->assertNotNull($tok3->fresh()->revoked_at);

        $afterExp = $this->lifecycle->restoreSubscription($biz->id, 'admin-1', 'Hold lifted late', $t0->addSeconds(4000));
        $this->assertNull($afterExp);
        $this->assertSame(BusinessSubscription::STATUS_EXPIRED, $s2->fresh()->status);
    }

    public function test_reference_slots_track_status_transitions_reconciled_sentinel_provider_namespaces_and_db_constraints(): void
    {
        $bizA = $this->createBusiness('biz-slot-tx-a');
        $bizB = $this->createBusiness('biz-slot-tx-b');
        $plan = $this->createPlan('p_slots', 24900);
        $t0 = CarbonImmutable::create(2026, 4, 3, 0, 0, 0, 'UTC');

        // INITIATED -> FAILED leaves slots NULL so external ref does not collide
        $init = $this->purchases->initiatePublicPurchase($bizA->id, $plan->id, 'OWNER', 'owner-a', SubscriptionPayment::GATEWAY_PAYTM, 'slot-init-1', 'shared_order_ref', null, $t0);
        $this->assertNull($init->fresh()->verified_reference_slot);
        $failed = $this->purchases->recordPaymentFailure($bizA->id, (string) $init->id, 'Timed out', 'GATEWAY', 'paytm', 'shared_order_ref', $t0->addMinute());
        $this->assertNull($failed->fresh()->verified_reference_slot);
        $this->assertNull($failed->fresh()->refund_reference_slot);

        // RECONCILED_PAID sentinel leaves verified_reference_slot NULL across multiple businesses
        $recPayA = $this->purchases->initiatePublicPurchase($bizA->id, $plan->id, 'OWNER', 'owner-a', SubscriptionPayment::GATEWAY_RAZORPAY, 'slot-rec-a', null, null, $t0->addMinutes(2));
        $recPayB = $this->purchases->initiatePublicPurchase($bizB->id, $plan->id, 'OWNER', 'owner-b', SubscriptionPayment::GATEWAY_RAZORPAY, 'slot-rec-b', null, null, $t0->addMinutes(3));
        $verRecA = $this->purchases->verifyPaymentAndCreateEntitlement($bizA->id, (string) $recPayA->id, 'SYSTEM', 'reconcile', 'RECONCILED_PAID', $t0->addMinutes(4));
        $verRecB = $this->purchases->verifyPaymentAndCreateEntitlement($bizB->id, (string) $recPayB->id, 'SYSTEM', 'reconcile', 'RECONCILED_PAID', $t0->addMinutes(5));
        $this->assertNull($verRecA['payment']->fresh()->verified_reference_slot);
        $this->assertNull($verRecB['payment']->fresh()->verified_reference_slot);

        // Provider namespace isolation allows PAYTM and RAZORPAY to reuse the same ref independently,
        // and tracks verified_reference_slot & refund_reference_slot across D4 transitions.
        $resPaytm = $this->purchases->purchasePublicPlan($bizA->id, $plan->id, 'OWNER', 'owner-a', 'gw_ns_ref_1', SubscriptionPayment::GATEWAY_PAYTM, 'slot-gw-ptm', $t0->addMinutes(6));
        $resRzp = $this->purchases->purchasePublicPlan($bizB->id, $plan->id, 'OWNER', 'owner-b', 'gw_ns_ref_1', SubscriptionPayment::GATEWAY_RAZORPAY, 'slot-gw-rzp', $t0->addMinutes(7));

        $paytm = $resPaytm['payment']->fresh();
        $rzp = $resRzp['payment']->fresh();
        $this->assertSame('PAYTM:gw_ns_ref_1', $paytm->verified_reference_slot);
        $this->assertSame('RAZORPAY:gw_ns_ref_1', $rzp->verified_reference_slot);

        $this->lifecycle->cancelSubscription($bizA->id, (string) $resPaytm['subscription']->id, 'su-1', 'Cancel for slot check', $t0->addMinutes(8));
        $req = $this->lifecycle->requestRefund($bizA->id, (string) $paytm->id, 'su-1', 'Request refund', $t0->addMinutes(9));
        $this->assertSame('PAYTM:gw_ns_ref_1', $req->verified_reference_slot);
        $this->assertNull($req->refund_reference_slot);

        $proc = $this->lifecycle->markRefundProcessing($bizA->id, (string) $paytm->id, 'GATEWAY', 'paytm', 'rfnd_slot_1', 'Processing', $t0->addMinutes(10));
        $this->assertSame('PAYTM:gw_ns_ref_1', $proc->verified_reference_slot);
        $this->assertSame('PAYTM:rfnd_slot_1', $proc->refund_reference_slot);

        $conf = $this->lifecycle->confirmRefund($bizA->id, (string) $paytm->id, 'GATEWAY', 'paytm', 'rfnd_slot_1', 'Confirmed', $t0->addMinutes(11));
        $this->assertSame('PAYTM:gw_ns_ref_1', $conf->verified_reference_slot);
        $this->assertSame('PAYTM:rfnd_slot_1', $conf->refund_reference_slot);

        // Verify raw DB unique constraints fire and map deterministically to 409 DUPLICATE_PAYMENT_REFERENCE / DUPLICATE_REFUND_REFERENCE
        try {
            DB::table('subscription_payments')->insert([
                'id' => 'pay-db-dup-ver',
                'business_id' => $bizB->id,
                'plan_id' => $plan->id,
                'payment_type' => SubscriptionPayment::TYPE_PUBLIC_PURCHASE,
                'amount_paise' => 24900,
                'currency' => 'INR',
                'gateway_provider' => 'PAYTM',
                'payment_reference' => 'gw_ns_ref_1',
                'verified_reference_slot' => 'PAYTM:gw_ns_ref_1',
                'idempotency_key' => 'slot-db-dup-1',
                'status' => SubscriptionPayment::STATUS_VERIFIED,
                'created_at' => $t0->format('Y-m-d H:i:s'),
                'updated_at' => $t0->format('Y-m-d H:i:s'),
            ]);
            $this->fail('Expected QueryException on sp_verified_ref_slot_unique.');
        } catch (QueryException $e) {
            $mapped = SubscriptionPayment::mapUniqueConstraintException($e);
            $this->assertNotNull($mapped);
            $this->assertSame('DUPLICATE_PAYMENT_REFERENCE', $mapped->errorCode);
            $this->assertSame(409, $mapped->statusCode);
        }

        try {
            DB::table('subscription_payments')->insert([
                'id' => 'pay-db-dup-rfnd',
                'business_id' => $bizB->id,
                'plan_id' => $plan->id,
                'payment_type' => SubscriptionPayment::TYPE_PUBLIC_PURCHASE,
                'amount_paise' => 24900,
                'currency' => 'INR',
                'gateway_provider' => 'PAYTM',
                'payment_reference' => 'unique_ref_for_rfnd_test',
                'verified_reference_slot' => 'PAYTM:unique_ref_for_rfnd_test',
                'refund_reference' => 'rfnd_slot_1',
                'refund_reference_slot' => 'PAYTM:rfnd_slot_1',
                'idempotency_key' => 'slot-db-dup-2',
                'status' => SubscriptionPayment::STATUS_REFUNDED,
                'created_at' => $t0->format('Y-m-d H:i:s'),
                'updated_at' => $t0->format('Y-m-d H:i:s'),
            ]);
            $this->fail('Expected QueryException on sp_refund_ref_slot_unique.');
        } catch (QueryException $e) {
            $mapped = SubscriptionPayment::mapUniqueConstraintException($e);
            $this->assertNotNull($mapped);
            $this->assertSame('DUPLICATE_REFUND_REFERENCE', $mapped->errorCode);
            $this->assertSame(409, $mapped->statusCode);
        }
    }
}
