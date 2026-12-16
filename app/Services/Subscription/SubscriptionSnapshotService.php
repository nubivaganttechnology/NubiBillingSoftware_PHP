<?php

namespace App\Services\Subscription;

use App\Exceptions\SubscriptionException;
use App\Models\BusinessSubscription;
use App\Models\BusinessSubscriptionFeature;
use App\Models\BusinessSubscriptionLimit;
use App\Models\Plan;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Schema;

/**
 * Captures immutable entitlement instances and feature/limit snapshots from plan templates.
 */
class SubscriptionSnapshotService
{
    /**
     * Allocate the next strictly monotonic immutable queue sequence for a business.
     * Caller MUST hold a transaction lock on the business row.
     */
    public function allocateNextQueueSequence(string $businessId): int
    {
        $maxSequence = BusinessSubscription::query()
            ->where('business_id', $businessId)
            ->max('queue_sequence');

        return ((int) ($maxSequence ?? 0)) + 1;
    }

    /**
     * Create a new BusinessSubscription with frozen plan, feature, and limit snapshots.
     * Caller MUST hold a transaction lock on the business row.
     */
    public function createEntitlementFromPlan(
        string $businessId,
        Plan $plan,
        string $status,
        string $sourceChannel,
        CarbonImmutable $nowUtc,
        ?string $idempotencyKey = null,
        ?string $actorType = null,
        ?string $actorId = null,
        ?string $pausedBySubscriptionId = null,
    ): BusinessSubscription {
        if (($plan->isPrivate() || $plan->isPerpetual()) && (string) $plan->target_business_id !== $businessId) {
            throw new SubscriptionException(
                'Private or perpetual plan does not belong to the target business.',
                'PRIVATE_PLAN_MISMATCH',
                403
            );
        }

        if ($plan->isPerpetual()) {
            if (! $plan->isPrivate()) {
                throw new SubscriptionException(
                    'Enterprise perpetual licences must be targeted to a specific business.',
                    'PERPETUAL_MUST_BE_PRIVATE',
                    422
                );
            }
            if ((int) $plan->duration_seconds !== 0) {
                throw new SubscriptionException(
                    'Perpetual enterprise plans must have zero duration seconds.',
                    'INVALID_PERPETUAL_DURATION',
                    422
                );
            }
        } elseif ($plan->duration_seconds <= 0) {
            throw new SubscriptionException(
                'Plan duration must be greater than zero seconds.',
                'INVALID_PLAN_DURATION',
                422
            );
        }

        $queueSequence = $this->allocateNextQueueSequence($businessId);
        $isActivating = strtoupper($status) === BusinessSubscription::STATUS_ACTIVE;
        $isPaused = strtoupper($status) === BusinessSubscription::STATUS_PAUSED;
        $durationSnapshot = $plan->isPerpetual() ? 0 : (int) $plan->duration_seconds;

        $attributes = [
            'business_id' => $businessId,
            'plan_id' => $plan->id,
            'plan_code_snapshot' => $plan->code,
            'plan_name_snapshot' => $plan->name,
            'plan_visibility_snapshot' => strtoupper((string) $plan->visibility),
            'target_business_id_snapshot' => $plan->target_business_id,
            'plan_version_snapshot' => (int) $plan->plan_version,
            'price_paise_snapshot' => (int) $plan->price_paise,
            'currency_snapshot' => (string) $plan->currency,
            'duration_seconds_snapshot' => $durationSnapshot,
            'snapshot_locked_at' => $nowUtc,
            'status' => strtoupper($status),
            'queue_sequence' => $queueSequence,
            'purchased_at' => $nowUtc,
            'activated_at' => $isActivating ? $nowUtc : null,
            'starts_at' => $isActivating ? $nowUtc : null,
            'expires_at' => ($isActivating && ! $plan->isPerpetual()) ? $nowUtc->addSeconds($durationSnapshot) : null,
            'paused_at' => $isPaused ? $nowUtc : null,
            'paused_by_subscription_id' => $isPaused ? $pausedBySubscriptionId : null,
            'selected_by_actor_type' => $actorType !== null ? strtoupper($actorType) : null,
            'selected_by_actor_id' => $actorId,
            'source_channel' => strtoupper($sourceChannel),
            'idempotency_key' => $idempotencyKey,
        ];
        if (Schema::hasColumn('business_subscriptions', 'entitlement_mode_snapshot')) {
            $attributes['entitlement_mode_snapshot'] = $plan->entitlementMode();
        }

        $subscription = new BusinessSubscription($attributes);
        $subscription->syncActiveSlot();
        $subscription->save();

        $plan->loadMissing(['features', 'limits']);

        foreach ($plan->features as $feature) {
            BusinessSubscriptionFeature::create([
                'business_subscription_id' => (string) $subscription->id,
                'feature_key' => (string) $feature->feature_key,
                'is_enabled' => (bool) $feature->is_enabled,
                'created_at' => $nowUtc,
            ]);
        }

        foreach ($plan->limits as $limit) {
            BusinessSubscriptionLimit::create([
                'business_subscription_id' => (string) $subscription->id,
                'limit_key' => (string) $limit->limit_key,
                'limit_value' => $limit->limit_value !== null ? (int) $limit->limit_value : null,
                'limit_period' => $limit->limit_period,
                'created_at' => $nowUtc,
            ]);
        }

        return $subscription->load(['featureSnapshots', 'limitSnapshots']);
    }
}
