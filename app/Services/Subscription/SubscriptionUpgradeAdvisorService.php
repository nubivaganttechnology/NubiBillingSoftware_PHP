<?php

namespace App\Services\Subscription;

use App\Jobs\SendFcmNotificationJob;
use App\Models\BusinessSubscription;
use App\Models\Plan;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Schema;

/**
 * Evaluates a business's actual resource/daily usage against its current subscription
 * limits and notifies the business owner when a higher public plan is recommended.
 */
class SubscriptionUpgradeAdvisorService
{
    private const USAGE_THRESHOLD_PERCENT = 80;

    public function __construct(
        private readonly SubscriptionEntitlementService $entitlements,
        private readonly SubscriptionLimitEnforcer $limitEnforcer,
    ) {}

    /**
     * Evaluate usage for a specific limit (or all core limits) and send a
     * deduplicated upgrade recommendation notification if usage is high.
     *
     * @param  list<string>|null  $limitKeys
     */
    public function evaluateAndNotify(
        string $businessId,
        ?array $limitKeys = null,
        ?CarbonImmutable $atUtc = null,
    ): ?array {
        if ($businessId === ''
            || ! Schema::hasTable('business_subscriptions')
            || ! Schema::hasTable('plans')
            || ! Schema::hasTable('plan_limits')) {
            return null;
        }

        $nowUtc = ($atUtc ?? CarbonImmutable::now('UTC'))->utc();
        $resolved = $this->entitlements->resolveForBusiness($businessId, $nowUtc);
        if (! ($resolved['has_active_subscription'] ?? false)) {
            return null;
        }

        $limits = is_array($resolved['limits'] ?? null) ? $resolved['limits'] : [];
        if ($limits === []) {
            return null;
        }

        $activeSub = $resolved['active_subscription'] ?? null;
        $currentPlanId = $activeSub instanceof BusinessSubscription ? (int) $activeSub->plan_id : null;
        $currentPlanName = $activeSub instanceof BusinessSubscription
            ? (string) $activeSub->plan_name_snapshot
            : 'Current Plan';

        $candidateKeys = $limitKeys ?? ['max_monthly_bills', 'max_staff_users', 'max_outlets', 'max_products'];

        foreach ($candidateKeys as $limitKey) {
            $limit = $limits[$limitKey] ?? null;
            if (! is_array($limit) || ! array_key_exists('value', $limit) || $limit['value'] === null) {
                continue;
            }

            $limitValue = (int) $limit['value'];
            if ($limitValue <= 0) {
                continue;
            }

            $period = isset($limit['period']) ? strtoupper((string) $limit['period']) : null;
            $currentUsage = $this->limitEnforcer->countCurrentUsage($businessId, $limitKey, $period, $nowUtc);
            $usagePercent = (int) round(($currentUsage / $limitValue) * 100);
            $projectedHighDailyPace = $this->isDailyPaceExceedingMonthlyLimit(
                $limitKey,
                $period,
                $currentUsage,
                $limitValue,
                $nowUtc
            );

            if ($usagePercent < self::USAGE_THRESHOLD_PERCENT && ! $projectedHighDailyPace) {
                continue;
            }

            $recommendedPlan = $this->findBetterPublicPlan($currentPlanId, $limitKey, $limitValue);
            if (! $recommendedPlan) {
                continue;
            }

            $label = $this->humanLimitLabel($limitKey);
            $recLimit = $recommendedPlan->limits->firstWhere('limit_key', $limitKey);
            $recLimitText = ($recLimit && $recLimit->limit_value !== null)
                ? number_format((int) $recLimit->limit_value)
                : 'Unlimited';

            $priceRupees = number_format(((int) $recommendedPlan->price_paise) / 100, 0);
            $reasonLine = $projectedHighDailyPace && $usagePercent < self::USAGE_THRESHOLD_PERCENT
                ? "Your daily billing pace on {$currentPlanName} is trending above your {$limitValue} {$label} limit ({$currentUsage} used so far)."
                : "You've used {$currentUsage} of {$limitValue} {$label} ({$usagePercent}%) on {$currentPlanName}.";

            $title = "Upgrade Recommended: {$recommendedPlan->name}";
            $body = "{$reasonLine} Upgrade to {$recommendedPlan->name} ({$recommendedPlan->currency} {$priceRupees}) for {$recLimitText} {$label}. Tap to view plans.";

            $data = [
                'target_screen' => 'subscription',
                'category' => 'SUBSCRIPTION',
                'type' => 'plan_upgrade_recommended',
                'business_id' => $businessId,
                'current_plan_id' => $currentPlanId !== null ? (string) $currentPlanId : '',
                'current_plan_name' => $currentPlanName,
                'recommended_plan_id' => (string) $recommendedPlan->id,
                'recommended_plan_code' => (string) $recommendedPlan->code,
                'recommended_plan_name' => (string) $recommendedPlan->name,
                'limit_key' => $limitKey,
                'current_usage' => (string) $currentUsage,
                'limit_value' => (string) $limitValue,
                'usage_percent' => (string) $usagePercent,
                'dedupe_key' => "upgrade_rec:{$businessId}:{$limitKey}",
                'dedupe_hours' => '24',
            ];

            SendFcmNotificationJob::dispatch(
                null,
                null,
                $title,
                $body,
                $data,
                $businessId
            );

            return [
                'business_id' => $businessId,
                'limit_key' => $limitKey,
                'current_usage' => $currentUsage,
                'limit_value' => $limitValue,
                'usage_percent' => $usagePercent,
                'recommended_plan_id' => (int) $recommendedPlan->id,
                'recommended_plan_name' => (string) $recommendedPlan->name,
            ];
        }

        return null;
    }

    private function isDailyPaceExceedingMonthlyLimit(
        string $limitKey,
        ?string $period,
        int $currentUsage,
        int $limitValue,
        CarbonImmutable $nowUtc,
    ): bool {
        if ($limitKey !== 'max_monthly_bills' || strtoupper((string) $period) === 'DAILY') {
            return false;
        }

        $elapsedDays = max(1, (int) $nowUtc->day);
        $daysInMonth = max(28, (int) $nowUtc->daysInMonth);
        if ($elapsedDays < 2 || $currentUsage < max(3, (int) ceil($limitValue * 0.15))) {
            return false;
        }

        $projectedUsage = ($currentUsage / $elapsedDays) * $daysInMonth;

        return $projectedUsage >= ($limitValue * 0.95);
    }

    private function findBetterPublicPlan(?int $currentPlanId, string $limitKey, int $currentLimitValue): ?Plan
    {
        $plans = Plan::query()
            ->publicActive()
            ->with('limits')
            ->orderBy('price_paise')
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();

        foreach ($plans as $plan) {
            if ($currentPlanId !== null && (int) $plan->id === $currentPlanId) {
                continue;
            }

            $planLimit = $plan->limits->firstWhere('limit_key', $limitKey);
            if (! $planLimit) {
                // Plan imposes no cap on this resource -> strictly better than bounded cap.
                return $plan;
            }

            if ($planLimit->limit_value === null || (int) $planLimit->limit_value > $currentLimitValue) {
                return $plan;
            }
        }

        return null;
    }

    private function humanLimitLabel(string $limitKey): string
    {
        return match ($limitKey) {
            'max_monthly_bills' => 'bills',
            'max_staff_users' => 'staff accounts',
            'max_outlets' => 'outlets',
            'max_products' => 'products',
            default => str_replace('_', ' ', $limitKey),
        };
    }
}
