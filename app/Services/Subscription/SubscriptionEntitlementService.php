<?php

namespace App\Services\Subscription;

use App\Models\BusinessFeatureEntitlement;
use App\Models\BusinessLimitOverride;
use App\Models\BusinessSubscription;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Resolves authoritative server-side subscription status, feature entitlements,
 * and resource limits for a business.
 */
class SubscriptionEntitlementService
{
    public function __construct(
        private readonly SubscriptionLedgerService $ledger,
        private readonly SubscriptionLifecycleService $lifecycle,
    ) {}

    /**
     * Resolve effective subscription status, features, limits, and queue for a business.
     * Enforces zero post-expiry grace period while automatically settling due queued plans.
     *
     * @return array<string, mixed>
     */
    public function resolveForBusiness(string $businessId, ?CarbonImmutable $atUtc = null): array
    {
        return $this->ledger->withBusinessLock(
            $businessId,
            fn ($business, CarbonImmutable $nowUtc): array => $this->resolveForBusinessLocked($businessId, $nowUtc),
            $atUtc
        );
    }

    /**
     * Internal locked resolver for callers already holding a business lock transaction.
     *
     * @return array<string, mixed>
     */
    public function resolveForBusinessLocked(string $businessId, CarbonImmutable $nowUtc): array
    {
        $suspended = BusinessSubscription::query()
            ->where('business_id', $businessId)
            ->where('status', BusinessSubscription::STATUS_SUSPENDED)
            ->lockForUpdate()
            ->first();

        $active = $suspended === null ? $this->lifecycle->processNaturalExpiryLocked($businessId, $nowUtc) : null;

        $allSubscriptions = BusinessSubscription::query()
            ->forBusiness($businessId)
            ->orderedQueue()
            ->get();

        $features = [];
        $limits = [];

        if ($active !== null && $active->isActive($nowUtc)) {
            $active->loadMissing(['featureSnapshots', 'limitSnapshots']);

            foreach ($active->featureSnapshots as $snap) {
                $features[(string) $snap->feature_key] = (bool) $snap->is_enabled;
            }

            foreach ($active->limitSnapshots as $snap) {
                $limits[(string) $snap->limit_key] = [
                    'value' => $snap->limit_value !== null ? (int) $snap->limit_value : null,
                    'period' => $snap->limit_period,
                ];
            }

            // Per-business SuperUser overrides supersede plan snapshot defaults.
            $featureOverrides = BusinessFeatureEntitlement::query()
                ->where('business_id', $businessId)
                ->activeAt($nowUtc)
                ->get();

            foreach ($featureOverrides as $override) {
                $features[(string) $override->feature_key] = (bool) $override->is_enabled;
            }

            $limitOverrides = BusinessLimitOverride::query()
                ->where('business_id', $businessId)
                ->activeAt($nowUtc)
                ->get();

            foreach ($limitOverrides as $override) {
                $limits[(string) $override->limit_key] = [
                    'value' => $override->limit_value !== null ? (int) $override->limit_value : null,
                    'period' => $override->limit_period,
                ];
            }

            // Global or business-targeted remote kill-switches disable matching features.
            if (Schema::hasTable('app_remote_feature_flags')) {
                $killedFlags = DB::table('app_remote_feature_flags')
                    ->where('is_enabled', 0)
                    ->where(function ($q) use ($businessId): void {
                        $q->whereNull('target_business_id')
                            ->orWhere('target_business_id', $businessId);
                    })
                    ->pluck('feature_key');

                foreach ($killedFlags as $killedKey) {
                    if (array_key_exists((string) $killedKey, $features)) {
                        $features[(string) $killedKey] = false;
                    }
                }
            }
        }

        $queuedCount = $allSubscriptions->where('status', BusinessSubscription::STATUS_UNUSED)->count();
        $pausedCount = $allSubscriptions->where('status', BusinessSubscription::STATUS_PAUSED)->count();
        $resolvedStatus = $suspended !== null
            ? BusinessSubscription::STATUS_SUSPENDED
            : (($active !== null && $active->isActive($nowUtc)) ? 'ACTIVE' : 'EXPIRED');

        return [
            'business_id' => $businessId,
            'has_active_subscription' => $suspended === null && $active !== null && $active->isActive($nowUtc),
            'status' => $resolvedStatus,
            'entitlement_mode' => ($suspended === null && $active !== null && $active->isActive($nowUtc))
                ? $active->entitlementMode()
                : null,
            'is_perpetual' => $suspended === null && $active !== null && $active->isActive($nowUtc) && $active->isPerpetualSnapshot(),
            'evaluated_at_utc' => $nowUtc->toIso8601String(),
            'active_subscription' => $active ? [
                'id' => (string) $active->id,
                'plan_code' => $active->plan_code_snapshot,
                'plan_name' => $active->plan_name_snapshot,
                'visibility' => $active->plan_visibility_snapshot,
                'entitlement_mode' => $active->entitlementMode(),
                'is_perpetual' => $active->isPerpetualSnapshot(),
                'queue_sequence' => (int) $active->queue_sequence,
                'starts_at' => $active->starts_at?->toIso8601String(),
                'expires_at' => $active->expires_at?->toIso8601String(),
            ] : null,
            'suspended_subscription' => $suspended ? [
                'id' => (string) $suspended->id,
                'plan_code' => $suspended->plan_code_snapshot,
                'plan_name' => $suspended->plan_name_snapshot,
                'entitlement_mode' => $suspended->entitlementMode(),
                'is_perpetual' => $suspended->isPerpetualSnapshot(),
                'reason' => $suspended->switch_reason,
                'expires_at' => $suspended->expires_at?->toIso8601String(),
            ] : null,
            'queued_count' => $queuedCount,
            'paused_count' => $pausedCount,
            'features' => $features,
            'limits' => $limits,
        ];
    }

    public function hasFeature(string $businessId, string $featureKey, ?CarbonImmutable $atUtc = null): bool
    {
        $resolved = $this->resolveForBusiness($businessId, $atUtc);

        return (bool) ($resolved['features'][$featureKey] ?? false);
    }

    /**
     * @return array{value: ?int, period: ?string}|null
     */
    public function getLimit(string $businessId, string $limitKey, ?CarbonImmutable $atUtc = null): ?array
    {
        $resolved = $this->resolveForBusiness($businessId, $atUtc);

        return $resolved['limits'][$limitKey] ?? null;
    }
}
