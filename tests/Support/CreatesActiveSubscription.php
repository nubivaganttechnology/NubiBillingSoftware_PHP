<?php

namespace Tests\Support;

use App\Models\Plan;
use App\Models\PlanFeature;
use App\Models\BusinessSubscription;
use App\Services\Subscription\SubscriptionPurchaseService;
use App\Services\Subscription\SubscriptionLimitEnforcer;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

trait CreatesActiveSubscription
{
    protected function createActiveSubscription(
        string $businessId,
        string $ownerId,
        array $features = [
            'pos.basic',
            'pos.barcode',
            'inventory.godowns',
            'inventory.batches',
            'hr.attendance_face',
            'hr.salary_khata',
            'reports.gst_tax',
        ],
    ): BusinessSubscription {
        if (! app()->environment('testing')) {
            throw new \RuntimeException(
                'Subscription fixture is restricted to testing.'
            );
        }

        if (
            DB::connection()->getDriverName() !== 'sqlite'
            || DB::connection()->getDatabaseName() !== ':memory:'
        ) {
            throw new \RuntimeException(
                'Subscription fixture requires isolated SQLite memory database.'
            );
        }

        $this->assertDatabaseHas('businesses', [
            'id' => $businessId,
        ]);

        $unique = (string) Str::uuid();

        $plan = Plan::create([
            'code' => 'TEST_'.str_replace('-', '', $unique),
            'name' => 'ERP Functional Test Plan',
            'visibility' => Plan::VISIBILITY_PUBLIC,
            'price_paise' => 99900,
            'currency' => 'INR',
            'duration_seconds' => 2592000,
            'plan_version' => 1,
            'is_active' => true,
        ]);

        foreach (array_unique($features) as $feature) {
            PlanFeature::create([
                'plan_id' => $plan->id,
                'feature_key' => $feature,
                'is_enabled' => true,
            ]);
        }

        $result = app(SubscriptionPurchaseService::class)
            ->purchasePublicPlan(
                $businessId,
                (int) $plan->id,
                'OWNER',
                $ownerId,
                'test_pay_'.$unique,
                'RAZORPAY',
                'test_idem_'.$unique,
                CarbonImmutable::now('UTC'),
            );

        app(SubscriptionLimitEnforcer::class)
            ->ensureActiveSubscription($businessId);

        foreach ($features as $feature) {
            app(SubscriptionLimitEnforcer::class)
                ->ensureAnyFeatureEnabled(
                    $businessId,
                    [$feature],
                );
        }

        return $result['subscription'];
    }
}
