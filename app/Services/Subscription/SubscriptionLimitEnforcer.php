<?php

namespace App\Services\Subscription;

use App\Exceptions\SubscriptionException;
use App\Models\BusinessSubscription;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Authoritative server-side enforcement for active subscription state,
 * resolved feature entitlements, and business resource limits.
 */
class SubscriptionLimitEnforcer
{
    public function __construct(
        private readonly SubscriptionEntitlementService $entitlements,
    ) {}

    /**
     * Ensure the business currently holds an active, un-suspended subscription with zero grace period.
     *
     * @return array<string, mixed>
     */
    public function ensureActiveSubscription(string $businessId, ?CarbonImmutable $atUtc = null): array
    {
        if (! Schema::hasTable('business_subscriptions')) {
            return [
                'business_id' => $businessId,
                'has_active_subscription' => true,
                'status' => 'ACTIVE',
                'features' => [],
                'limits' => [],
            ];
        }

        $resolved = $this->entitlements->resolveForBusiness($businessId, $atUtc);

        if (! ($resolved['has_active_subscription'] ?? false)) {
            $status = strtoupper((string) ($resolved['status'] ?? 'EXPIRED'));

            if ($status === BusinessSubscription::STATUS_SUSPENDED) {
                throw new SubscriptionException(
                    'Subscription access is currently suspended for this business.',
                    'SUBSCRIPTION_SUSPENDED',
                    403,
                    ['business_id' => $businessId, 'subscription_status' => BusinessSubscription::STATUS_SUSPENDED]
                );
            }

            $hasAnyHistory = BusinessSubscription::query()
                ->where('business_id', $businessId)
                ->exists();

            throw new SubscriptionException(
                $hasAnyHistory
                    ? 'Your business subscription has expired. Please renew or activate a queued plan to continue operational access.'
                    : 'An active subscription is required to access operational ERP features.',
                $hasAnyHistory ? 'SUBSCRIPTION_EXPIRED' : 'SUBSCRIPTION_REQUIRED',
                403,
                ['business_id' => $businessId, 'subscription_status' => $status]
            );
        }

        return $resolved;
    }

    /**
     * Ensure the business has an active subscription AND at least one of the listed feature flags enabled.
     *
     * @param  list<string>  $requiredAnyFeatures
     * @return array<string, mixed>
     */
    public function ensureAnyFeatureEnabled(
        string $businessId,
        array $requiredAnyFeatures,
        ?CarbonImmutable $atUtc = null,
    ): array {
        $resolved = $this->ensureActiveSubscription($businessId, $atUtc);

        if ($requiredAnyFeatures === [] || ! Schema::hasTable('business_subscriptions')) {
            return $resolved;
        }

        $features = is_array($resolved['features'] ?? null) ? $resolved['features'] : [];

        foreach ($requiredAnyFeatures as $featureKey) {
            if ((bool) ($features[$featureKey] ?? false) === true) {
                return $resolved;
            }
        }

        throw new SubscriptionException(
            'Your current subscription or remote feature configuration does not permit this feature.',
            'FEATURE_DISABLED',
            403,
            [
                'business_id' => $businessId,
                'required_features' => $requiredAnyFeatures,
            ]
        );
    }

    /**
     * Enforce a resource limit (e.g. max_outlets, max_staff_users, max_products, max_monthly_bills)
     * before creating new records. Existing records are always preserved.
     */
    public function enforceResourceLimit(
        string $businessId,
        string $limitKey,
        int $increment = 1,
        ?CarbonImmutable $atUtc = null,
    ): void {
        if (! Schema::hasTable('business_subscriptions')) {
            return;
        }

        $resolved = $this->ensureActiveSubscription($businessId, $atUtc);
        $limit = $resolved['limits'][$limitKey] ?? null;

        if (! is_array($limit) || ! array_key_exists('value', $limit) || $limit['value'] === null) {
            return;
        }

        $maxValue = (int) $limit['value'];
        $period = isset($limit['period']) ? strtoupper((string) $limit['period']) : null;
        $nowUtc = ($atUtc ?? CarbonImmutable::now('UTC'))->utc();

        $currentUsage = $this->countCurrentUsage($businessId, $limitKey, $period, $nowUtc);

        if (($currentUsage + $increment) > $maxValue) {
            throw new SubscriptionException(
                "Plan limit reached for '{$limitKey}' ({$currentUsage}/{$maxValue}). Upgrade or adjust overrides to add more.",
                'RESOURCE_LIMIT_EXCEEDED',
                403,
                [
                    'business_id' => $businessId,
                    'limit_key' => $limitKey,
                    'limit_value' => $maxValue,
                    'current_usage' => $currentUsage,
                    'period' => $period,
                ]
            );
        }
    }

    public function countCurrentUsage(
        string $businessId,
        string $limitKey,
        ?string $period,
        CarbonImmutable $nowUtc,
    ): int {
        return match ($limitKey) {
            'max_outlets' => $this->countActiveTableRows('outlets', $businessId),
            'max_products' => $this->countActiveTableRows('products', $businessId),
            'max_staff_users' => $this->countActiveEmployees($businessId),
            'max_monthly_bills' => $this->countInvoices($businessId, $period ?? 'MONTHLY', $nowUtc),
            default => 0,
        };
    }

    private function countActiveTableRows(string $table, string $businessId): int
    {
        if (! Schema::hasTable($table)) {
            return 0;
        }

        $query = DB::table($table)->where('business_id', $businessId);
        if (Schema::hasColumn($table, 'is_deleted')) {
            $query->where('is_deleted', 0);
        }

        return $query->count();
    }

    private function countActiveEmployees(string $businessId): int
    {
        if (! Schema::hasTable('employees')) {
            return 0;
        }

        $query = DB::table('employees');
        if (Schema::hasColumn('employees', 'is_deleted')) {
            $query->where('is_deleted', 0);
        }

        $rows = $query->get(['business_id', 'status', 'payload']);
        $count = 0;

        foreach ($rows as $row) {
            if (strtoupper((string) ($row->status ?? 'ACTIVE')) === 'DELETED') {
                continue;
            }

            if ((string) ($row->business_id ?? '') === $businessId) {
                $count++;

                continue;
            }

            $payload = json_decode((string) ($row->payload ?? ''), true);
            $fields = is_array($payload) ? ($payload['fields'] ?? $payload) : [];
            if (! is_array($fields)) {
                continue;
            }

            $bIds = $fields['businessIds'] ?? ($fields['businessId'] ?? ($fields['business_id'] ?? []));
            if (! is_array($bIds)) {
                $bIds = [$bIds];
            }

            $normalized = array_map(
                static fn ($v): string => is_array($v) ? (string) ($v['stringValue'] ?? '') : (string) $v,
                $bIds
            );

            if (in_array($businessId, $normalized, true)) {
                $count++;
            }
        }

        return $count;
    }

    private function countInvoices(string $businessId, string $period, CarbonImmutable $nowUtc): int
    {
        if (! Schema::hasTable('invoices')) {
            return 0;
        }

        $query = DB::table('invoices')->where('business_id', $businessId);
        if (Schema::hasColumn('invoices', 'is_deleted')) {
            $query->where('is_deleted', 0);
        }
        if (Schema::hasColumn('invoices', 'status')) {
            $query->where('status', '!=', 'CANCELLED');
        }

        $normalizedPeriod = strtoupper($period);
        if ($normalizedPeriod === 'MONTHLY') {
            $monthStart = $nowUtc->startOfMonth()->format('Y-m-d H:i:s');
            $nextMonthStart = $nowUtc->startOfMonth()->addMonth()->format('Y-m-d H:i:s');
            $query->where('created_at', '>=', $monthStart)
                ->where('created_at', '<', $nextMonthStart);
        } elseif ($normalizedPeriod === 'DAILY') {
            $dayStart = $nowUtc->startOfDay()->format('Y-m-d H:i:s');
            $nextDayStart = $nowUtc->startOfDay()->addDay()->format('Y-m-d H:i:s');
            $query->where('created_at', '>=', $dayStart)
                ->where('created_at', '<', $nextDayStart);
        }

        return $query->count();
    }
}
