<?php

namespace App\Services\Subscription;

use App\Exceptions\SubscriptionException;
use App\Models\BusinessSubscription;
use App\Models\Plan;
use App\Models\SubscriptionAuditLog;
use App\Models\SubscriptionPayment;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Schema;

/**
 * Transactional lifecycle engine for activation, Switch Now, natural expiry,
 * D1 deferred private-plan activation & unused public-queue pause/resume,
 * and D4 separated administrative cancellation & verified refund workflows.
 */
class SubscriptionLifecycleService
{
    public function __construct(
        private readonly SubscriptionLedgerService $ledger,
    ) {}

    /**
     * Activate or schedule a verified private subscription under business lock.
     * Per D1, an already-active public subscription is never paused; private activation
     * is deferred to SCHEDULED until the active public subscription naturally expires.
     */
    public function activatePrivateSubscription(
        string $businessId,
        string $privateSubscriptionId,
        string $actorId,
        ?string $reason = null,
        ?CarbonImmutable $atUtc = null,
    ): BusinessSubscription {
        if (trim($actorId) === '') {
            throw new SubscriptionException(
                'Private subscription activation requires an authorized administrator ID.',
                'ADMIN_ACTOR_REQUIRED',
                403
            );
        }

        return $this->ledger->withBusinessLock($businessId, function ($business, CarbonImmutable $nowUtc) use (
            $businessId,
            $privateSubscriptionId,
            $actorId,
            $reason,
        ): BusinessSubscription {
            $privateSub = BusinessSubscription::query()
                ->where('id', $privateSubscriptionId)
                ->where('business_id', $businessId)
                ->lockForUpdate()
                ->first();

            if (! $privateSub || ! $privateSub->isPrivateSnapshot()) {
                throw new SubscriptionException(
                    'Private subscription not found for this business.',
                    'PRIVATE_SUBSCRIPTION_NOT_FOUND',
                    404
                );
            }

            if (in_array(strtoupper((string) $privateSub->status), [
                BusinessSubscription::STATUS_ACTIVE,
                BusinessSubscription::STATUS_SCHEDULED,
            ], true)) {
                return $privateSub;
            }

            if (! in_array(strtoupper((string) $privateSub->status), [
                BusinessSubscription::STATUS_PENDING_PAYMENT,
                BusinessSubscription::STATUS_UNUSED,
            ], true)) {
                throw new SubscriptionException(
                    'Private subscription is not eligible for activation.',
                    'INVALID_TRANSITION',
                    422
                );
            }

            $hasVerifiedPayment = SubscriptionPayment::query()
                ->where('business_id', $businessId)
                ->where('business_subscription_id', (string) $privateSub->id)
                ->where('status', SubscriptionPayment::STATUS_VERIFIED)
                ->whereNotNull('verified_by')
                ->exists();

            if (! $hasVerifiedPayment) {
                throw new SubscriptionException(
                    'Private subscription requires verified payment before activation.',
                    'PAYMENT_NOT_VERIFIED',
                    422
                );
            }

            return $this->activatePrivateSubscriptionLocked($businessId, $privateSub, $actorId, $reason, $nowUtc);
        }, $atUtc);
    }

    /**
     * Activate or defer a verified private subscription when the business lock is already held.
     */
    public function activatePrivateSubscriptionLocked(
        string $businessId,
        BusinessSubscription $privateSub,
        string $actorId,
        ?string $reason,
        CarbonImmutable $nowUtc,
    ): BusinessSubscription {
        // Settle any overdue active subscription first so we do not defer behind an already-expired plan.
        $this->processNaturalExpiryLocked($businessId, $nowUtc);

        $currentActive = BusinessSubscription::query()
            ->where('active_business_id', $businessId)
            ->lockForUpdate()
            ->first();

        if ($currentActive && (string) $currentActive->id === (string) $privateSub->id) {
            return $privateSub->fresh(['featureSnapshots', 'limitSnapshots']);
        }

        if (in_array(strtoupper((string) $privateSub->status), [
            BusinessSubscription::STATUS_CANCELLED,
            BusinessSubscription::STATUS_TERMINATED,
            BusinessSubscription::STATUS_EXPIRED,
        ], true)) {
            throw new SubscriptionException(
                'Cancelled, terminated, or expired private subscription cannot be activated.',
                'INVALID_TRANSITION',
                409
            );
        }

        if ($currentActive && $currentActive->isPerpetualSnapshot()) {
            throw new SubscriptionException(
                'Business already holds an active enterprise perpetual licence. Revoke it before activating another plan.',
                'PERPETUAL_LICENSE_ALREADY_ACTIVE',
                409
            );
        }

        if ($privateSub->isPerpetualSnapshot() && Schema::hasColumn('business_subscriptions', 'entitlement_mode_snapshot')) {
            $otherScheduledPerpetual = BusinessSubscription::query()
                ->where('business_id', $businessId)
                ->where('id', '!=', (string) $privateSub->id)
                ->where('entitlement_mode_snapshot', Plan::MODE_PERPETUAL)
                ->where('status', BusinessSubscription::STATUS_SCHEDULED)
                ->lockForUpdate()
                ->exists();
            if ($otherScheduledPerpetual) {
                throw new SubscriptionException(
                    'Another enterprise perpetual licence is already scheduled for this business.',
                    'PERPETUAL_LICENSE_ALREADY_SCHEDULED',
                    409
                );
            }
        }

        if ($currentActive && (string) $currentActive->id !== (string) $privateSub->id) {
            // D1: Do not pause an active public subscription; defer private activation until natural expiry.
            if ($currentActive->isPublicSnapshot()) {
                $prevPrivate = ['status' => $privateSub->status];
                $privateSub->status = BusinessSubscription::STATUS_SCHEDULED;
                $privateSub->syncActiveSlot();
                $privateSub->selected_by_actor_type = SubscriptionAuditLog::ACTOR_SUPERUSER;
                $privateSub->selected_by_actor_id = $actorId;
                $privateSub->source_channel = BusinessSubscription::SOURCE_SUPERUSER_ADMIN;
                $privateSub->switch_reason = $reason ?? 'Scheduled to activate after active public subscription expires';
                $privateSub->version = ((int) $privateSub->version) + 1;
                $privateSub->save();

                $this->ledger->recordAudit(
                    businessId: $businessId,
                    eventType: 'PRIVATE_SUBSCRIPTION_SCHEDULED',
                    actorType: SubscriptionAuditLog::ACTOR_SUPERUSER,
                    actorId: $actorId,
                    businessSubscriptionId: (string) $privateSub->id,
                    relatedSubscriptionId: (string) $currentActive->id,
                    reason: $reason ?? 'Deferred private activation until active public subscription naturally expires',
                    previousState: $prevPrivate,
                    newState: [
                        'status' => BusinessSubscription::STATUS_SCHEDULED,
                        'scheduled_after_subscription_id' => (string) $currentActive->id,
                        'scheduled_after_expires_at' => $currentActive->expires_at?->toIso8601String(),
                        'queue_sequence' => (int) $privateSub->queue_sequence,
                    ],
                    occurredAtUtc: $nowUtc,
                );

                return $privateSub->fresh(['featureSnapshots', 'limitSnapshots']);
            }

            // Replacing an active private subscription terminates only the prior active private plan.
            $prevActive = ['status' => $currentActive->status];
            $currentActive->status = BusinessSubscription::STATUS_TERMINATED;
            $currentActive->syncActiveSlot();
            $currentActive->terminated_at = $nowUtc;
            $currentActive->terminated_by_subscription_id = (string) $privateSub->id;
            $currentActive->switch_reason = $reason ?? 'Replaced by new private plan';
            $currentActive->version = ((int) $currentActive->version) + 1;
            $currentActive->save();

            BusinessSubscription::query()
                ->where('business_id', $businessId)
                ->where('status', BusinessSubscription::STATUS_PAUSED)
                ->where('paused_by_subscription_id', (string) $currentActive->id)
                ->update([
                    'paused_by_subscription_id' => (string) $privateSub->id,
                    'updated_at' => $nowUtc->format('Y-m-d H:i:s'),
                ]);

            $this->ledger->recordAudit(
                businessId: $businessId,
                eventType: 'PRIVATE_SUBSCRIPTION_REPLACED',
                actorType: SubscriptionAuditLog::ACTOR_SUPERUSER,
                actorId: $actorId,
                businessSubscriptionId: (string) $currentActive->id,
                relatedSubscriptionId: (string) $privateSub->id,
                reason: $reason ?? 'Replaced by new private plan',
                previousState: $prevActive,
                newState: ['status' => BusinessSubscription::STATUS_TERMINATED],
                occurredAtUtc: $nowUtc,
            );
        }

        return $this->activatePrivateNowLocked(
            $businessId,
            $privateSub,
            SubscriptionAuditLog::ACTOR_SUPERUSER,
            $actorId,
            $reason ?? 'Private plan activated after payment verification',
            $nowUtc,
            $nowUtc
        );
    }

    /**
     * Customer-driven Switch Now: permanently terminates ONLY the current active public
     * subscription (no refund/carry-forward) and activates the selected unused public plan.
     */
    public function switchNow(
        string $businessId,
        string $targetSubscriptionId,
        string $actorType,
        string $actorId,
        ?string $reason = null,
        ?string $idempotencyKey = null,
        ?CarbonImmutable $atUtc = null,
    ): BusinessSubscription {
        if (strtoupper($actorType) === SubscriptionAuditLog::ACTOR_SYSTEM || trim($actorId) === '') {
            throw new SubscriptionException(
                'Switch Now requires an explicit user actor.',
                'INVALID_ACTOR',
                422
            );
        }

        return $this->ledger->withBusinessLock($businessId, function ($business, CarbonImmutable $nowUtc) use (
            $businessId,
            $targetSubscriptionId,
            $actorType,
            $actorId,
            $reason,
            $idempotencyKey,
        ): BusinessSubscription {
            if ($idempotencyKey !== null && $idempotencyKey !== '') {
                $priorSwitch = SubscriptionAuditLog::query()
                    ->where('business_id', $businessId)
                    ->where('event_type', 'SUBSCRIPTION_SWITCHED')
                    ->get()
                    ->first(fn (SubscriptionAuditLog $log): bool => ($log->new_state['idempotency_key'] ?? null) === $idempotencyKey);

                if ($priorSwitch && $priorSwitch->business_subscription_id !== null) {
                    $alreadySwitched = BusinessSubscription::query()
                        ->where('id', $priorSwitch->business_subscription_id)
                        ->first();
                    if ($alreadySwitched) {
                        return $alreadySwitched;
                    }
                }
            }

            // Process any overdue natural expiry first under the same business lock.
            $this->processNaturalExpiryLocked($businessId, $nowUtc);

            $isSuspended = BusinessSubscription::query()
                ->where('business_id', $businessId)
                ->where('status', BusinessSubscription::STATUS_SUSPENDED)
                ->lockForUpdate()
                ->exists();

            if ($isSuspended) {
                throw new SubscriptionException(
                    'Subscription access is currently suspended and cannot be switched until restored.',
                    'SUBSCRIPTION_SUSPENDED',
                    403
                );
            }

            $currentActive = BusinessSubscription::query()
                ->where('active_business_id', $businessId)
                ->lockForUpdate()
                ->first();

            if ($currentActive && $currentActive->isPerpetualSnapshot()) {
                throw new SubscriptionException(
                    'Customer switching is prohibited while an enterprise perpetual licence is active.',
                    'PERPETUAL_LICENSE_SWITCH_PROHIBITED',
                    403
                );
            }

            if ($currentActive && $currentActive->isPublicSnapshot()) {
                // Allow customer switch between public plans below; private active plans cannot be switched.
            } elseif ($currentActive && $currentActive->isPrivateSnapshot()) {
                throw new SubscriptionException(
                    'Customer switching is prohibited while a private subscription is active.',
                    'PRIVATE_PLAN_SWITCH_PROHIBITED',
                    403
                );
            }

            $target = BusinessSubscription::query()
                ->where('id', $targetSubscriptionId)
                ->where('business_id', $businessId)
                ->lockForUpdate()
                ->first();

            if (! $target) {
                throw new SubscriptionException(
                    'Selected subscription does not belong to this business.',
                    'SUBSCRIPTION_NOT_FOUND',
                    404
                );
            }

            if ($target->isPerpetualSnapshot()) {
                throw new SubscriptionException(
                    'Enterprise perpetual licences cannot be selected through customer switching.',
                    'PERPETUAL_LICENSE_SWITCH_PROHIBITED',
                    403
                );
            }

            if (! $target->isPublicSnapshot()) {
                throw new SubscriptionException(
                    'Private subscriptions cannot be selected through customer switching.',
                    'PRIVATE_PLAN_SWITCH_PROHIBITED',
                    403
                );
            }

            if (strtoupper((string) $target->status) !== BusinessSubscription::STATUS_UNUSED) {
                throw new SubscriptionException(
                    'Only an unused public subscription may be activated via Switch Now.',
                    'SUBSCRIPTION_NOT_ELIGIBLE',
                    409
                );
            }

            if ($currentActive && (string) $currentActive->id === (string) $target->id) {
                throw new SubscriptionException(
                    'Target subscription is already active.',
                    'SUBSCRIPTION_ALREADY_ACTIVE',
                    409
                );
            }

            $terminatedId = null;
            if ($currentActive) {
                $prevActive = [
                    'status' => $currentActive->status,
                    'expires_at' => $currentActive->expires_at?->toIso8601String(),
                ];
                $currentActive->status = BusinessSubscription::STATUS_TERMINATED;
                $currentActive->syncActiveSlot();
                $currentActive->terminated_at = $nowUtc;
                $currentActive->terminated_by_subscription_id = (string) $target->id;
                $currentActive->switch_reason = $reason ?? 'Customer Switch Now';
                $currentActive->version = ((int) $currentActive->version) + 1;
                $currentActive->save();
                $terminatedId = (string) $currentActive->id;

                $this->ledger->recordAudit(
                    businessId: $businessId,
                    eventType: 'SUBSCRIPTION_TERMINATED_ON_SWITCH',
                    actorType: $actorType,
                    actorId: $actorId,
                    businessSubscriptionId: (string) $currentActive->id,
                    relatedSubscriptionId: (string) $target->id,
                    reason: $reason ?? 'Customer Switch Now (remaining validity forfeited)',
                    previousState: $prevActive,
                    newState: [
                        'status' => BusinessSubscription::STATUS_TERMINATED,
                        'terminated_at' => $nowUtc->toIso8601String(),
                        'forfeited_without_refund' => true,
                    ],
                    occurredAtUtc: $nowUtc,
                );
            }

            $prevTarget = ['status' => $target->status, 'queue_sequence' => (int) $target->queue_sequence];
            $target->status = BusinessSubscription::STATUS_ACTIVE;
            $target->syncActiveSlot();
            $target->activated_at = $nowUtc;
            $target->starts_at = $nowUtc;
            $target->expires_at = $nowUtc->addSeconds((int) $target->duration_seconds_snapshot);
            $target->selected_by_actor_type = strtoupper($actorType);
            $target->selected_by_actor_id = $actorId;
            $target->switch_reason = $reason ?? 'Customer Switch Now';
            $target->source_channel = BusinessSubscription::SOURCE_ONLINE_CUSTOMER;
            $target->version = ((int) $target->version) + 1;
            $target->save();

            $this->ledger->recordAudit(
                businessId: $businessId,
                eventType: 'SUBSCRIPTION_SWITCHED',
                actorType: $actorType,
                actorId: $actorId,
                businessSubscriptionId: (string) $target->id,
                relatedSubscriptionId: $terminatedId,
                reason: $reason ?? 'Customer Switch Now',
                previousState: $prevTarget,
                newState: [
                    'status' => BusinessSubscription::STATUS_ACTIVE,
                    'starts_at' => $target->starts_at?->toIso8601String(),
                    'expires_at' => $target->expires_at?->toIso8601String(),
                    'queue_sequence' => (int) $target->queue_sequence,
                    'idempotency_key' => $idempotencyKey,
                ],
                occurredAtUtc: $nowUtc,
            );

            $this->ledger->invalidateBusinessLicensesLocked(
                businessId: $businessId,
                actorType: $actorType,
                actorId: $actorId,
                reason: 'Subscription switched immediately; previous license invalidated',
                nowUtc: $nowUtc,
                auditEventType: 'LICENSE_INVALIDATED_ON_SWITCH',
            );

            return $target->fresh(['featureSnapshots', 'limitSnapshots']);
        }, $atUtc);
    }

    /**
     * Process natural expiry for a business under lock, activating any scheduled private plan
     * (pausing unused public queue at activation) or next queued public plan.
     */
    public function processNaturalExpiry(string $businessId, ?CarbonImmutable $atUtc = null): ?BusinessSubscription
    {
        return $this->ledger->withBusinessLock(
            $businessId,
            fn ($business, CarbonImmutable $nowUtc): ?BusinessSubscription => $this->processNaturalExpiryLocked($businessId, $nowUtc),
            $atUtc
        );
    }

    /**
     * Internal locked expiry processor handling chained expiries and scheduled private transitions.
     */
    public function processNaturalExpiryLocked(string $businessId, CarbonImmutable $nowUtc): ?BusinessSubscription
    {
        $latestActivated = null;

        while (true) {
            $active = BusinessSubscription::query()
                ->where('active_business_id', $businessId)
                ->lockForUpdate()
                ->first();

            if (! $active || $active->expires_at === null || $nowUtc->lt($active->expires_at)) {
                return $latestActivated ?? $active;
            }

            $wasPrivate = $active->isPrivateSnapshot();
            $this->markExpiredLocked($businessId, $active, $nowUtc);

            $scheduledPrivate = BusinessSubscription::query()
                ->where('business_id', $businessId)
                ->where('plan_visibility_snapshot', Plan::VISIBILITY_PRIVATE)
                ->where('status', BusinessSubscription::STATUS_SCHEDULED)
                ->orderBy('queue_sequence')
                ->lockForUpdate()
                ->first();

            if ($scheduledPrivate) {
                $activationBase = ($active->expires_at !== null && $active->expires_at->lte($nowUtc))
                    ? $active->expires_at
                    : $nowUtc;

                $latestActivated = $this->activatePrivateNowLocked(
                    $businessId,
                    $scheduledPrivate,
                    SubscriptionAuditLog::ACTOR_SYSTEM,
                    $scheduledPrivate->selected_by_actor_id ?? 'EXPIRY_ENGINE',
                    $scheduledPrivate->switch_reason ?? 'Scheduled private activation upon preceding expiry',
                    $activationBase,
                    $nowUtc,
                    (string) $active->id
                );
            } elseif ($wasPrivate) {
                $latestActivated = $this->resumePausedPublicQueueLocked($businessId, $active, $nowUtc);
            } else {
                $latestActivated = $this->activateNextQueuedPublicLocked($businessId, $active, $nowUtc);
            }

            if ($latestActivated === null) {
                return null;
            }
        }
    }

    /**
     * D4 Step 1: Administratively cancel a subscription without marking verified payments REFUNDED.
     */
    public function cancelSubscription(
        string $businessId,
        string $subscriptionId,
        string $adminActorId,
        string $reason,
        ?CarbonImmutable $atUtc = null,
    ): BusinessSubscription {
        return $this->cancelOrRevokeSubscriptionLocked(
            businessId: $businessId,
            subscriptionId: $subscriptionId,
            adminActorId: $adminActorId,
            reason: $reason,
            requirePerpetual: false,
            atUtc: $atUtc,
        );
    }

    /**
     * Administratively revoke a business's enterprise perpetual licence, invalidate
     * all issued offline tokens, and resume any previously paused public queue items.
     */
    public function revokePerpetualLicense(
        string $businessId,
        string $subscriptionId,
        string $adminActorId,
        string $reason,
        ?CarbonImmutable $atUtc = null,
    ): BusinessSubscription {
        return $this->cancelOrRevokeSubscriptionLocked(
            businessId: $businessId,
            subscriptionId: $subscriptionId,
            adminActorId: $adminActorId,
            reason: $reason,
            requirePerpetual: true,
            atUtc: $atUtc,
        );
    }

    private function cancelOrRevokeSubscriptionLocked(
        string $businessId,
        string $subscriptionId,
        string $adminActorId,
        string $reason,
        bool $requirePerpetual,
        ?CarbonImmutable $atUtc = null,
    ): BusinessSubscription {
        if (trim($adminActorId) === '') {
            throw new SubscriptionException('Administrative cancellation requires an actor ID.', 'ADMIN_ACTOR_REQUIRED', 403);
        }
        if (trim($reason) === '') {
            throw new SubscriptionException('Administrative cancellation requires a non-empty reason.', 'REASON_REQUIRED', 422);
        }

        return $this->ledger->withBusinessLock($businessId, function ($business, CarbonImmutable $nowUtc) use (
            $businessId,
            $subscriptionId,
            $adminActorId,
            $reason,
            $requirePerpetual,
        ): BusinessSubscription {
            $sub = BusinessSubscription::query()
                ->where('id', $subscriptionId)
                ->where('business_id', $businessId)
                ->lockForUpdate()
                ->first();

            if (! $sub) {
                throw new SubscriptionException('Subscription not found for this business.', 'SUBSCRIPTION_NOT_FOUND', 404);
            }

            if ($requirePerpetual && ! $sub->isPerpetualSnapshot()) {
                throw new SubscriptionException('Target entitlement is not a perpetual enterprise licence.', 'NOT_A_PERPETUAL_LICENSE', 422);
            }

            if (strtoupper((string) $sub->status) === BusinessSubscription::STATUS_CANCELLED) {
                return $sub;
            }

            if (in_array(strtoupper((string) $sub->status), [
                BusinessSubscription::STATUS_TERMINATED,
                BusinessSubscription::STATUS_EXPIRED,
            ], true)) {
                throw new SubscriptionException(
                    'Terminated or expired subscriptions cannot be cancelled.',
                    'INVALID_TRANSITION',
                    409
                );
            }

            $wasActivePrivateOrPerpetual = strtoupper((string) $sub->status) === BusinessSubscription::STATUS_ACTIVE
                && ($sub->isPrivateSnapshot() || $sub->isPerpetualSnapshot());
            $prevState = [
                'status' => $sub->status,
                'entitlement_mode' => $sub->entitlementMode(),
                'queue_sequence' => (int) $sub->queue_sequence,
                'expires_at' => $sub->expires_at?->toIso8601String(),
            ];

            $sub->status = BusinessSubscription::STATUS_CANCELLED;
            $sub->syncActiveSlot();
            $sub->cancelled_at = $nowUtc;
            $sub->cancellation_reason = $reason;
            $sub->version = ((int) $sub->version) + 1;
            $sub->save();

            // Only unpaid INITIATED payment attempts transition to CANCELLED; VERIFIED payments require separate refund workflow.
            $initiatedPayments = SubscriptionPayment::query()
                ->where('business_id', $businessId)
                ->where('business_subscription_id', (string) $sub->id)
                ->where('status', SubscriptionPayment::STATUS_INITIATED)
                ->lockForUpdate()
                ->get();

            foreach ($initiatedPayments as $payment) {
                $payment->status = SubscriptionPayment::STATUS_CANCELLED;
                $payment->save();

                $this->ledger->recordPaymentEvent(
                    payment: $payment,
                    fromStatus: SubscriptionPayment::STATUS_INITIATED,
                    toStatus: SubscriptionPayment::STATUS_CANCELLED,
                    actorType: SubscriptionAuditLog::ACTOR_SUPERUSER,
                    actorId: $adminActorId,
                    reason: $reason,
                    occurredAtUtc: $nowUtc,
                );
            }

            $isPerpetual = $sub->isPerpetualSnapshot();
            $this->ledger->recordAudit(
                businessId: $businessId,
                eventType: $isPerpetual ? 'PERPETUAL_LICENSE_REVOKED_ADMIN' : 'SUBSCRIPTION_CANCELLED_ADMIN',
                actorType: SubscriptionAuditLog::ACTOR_SUPERUSER,
                actorId: $adminActorId,
                businessSubscriptionId: (string) $sub->id,
                reason: $reason,
                previousState: $prevState,
                newState: [
                    'status' => BusinessSubscription::STATUS_CANCELLED,
                    'entitlement_mode' => $sub->entitlementMode(),
                    'cancelled_at' => $nowUtc->toIso8601String(),
                    'queue_sequence' => (int) $sub->queue_sequence,
                ],
                occurredAtUtc: $nowUtc,
            );

            $this->ledger->invalidateBusinessLicensesLocked(
                businessId: $businessId,
                actorType: SubscriptionAuditLog::ACTOR_SUPERUSER,
                actorId: $adminActorId,
                reason: $isPerpetual ? "Enterprise perpetual licence revoked: {$reason}" : "Subscription cancelled: {$reason}",
                nowUtc: $nowUtc,
                auditEventType: $isPerpetual ? 'LICENSE_INVALIDATED_ON_PERPETUAL_REVOCATION' : 'LICENSE_INVALIDATED_ON_CANCELLATION',
                onlySubscriptionId: (string) $sub->id,
            );

            if ($wasActivePrivateOrPerpetual) {
                $this->resumePausedPublicQueueLocked($businessId, $sub, $nowUtc, $adminActorId);
            }

            return $sub->fresh(['featureSnapshots', 'limitSnapshots', 'payments']);
        }, $atUtc);
    }

    /**
     * D4 Step 2: Request a refund for a verified payment of a cancelled subscription.
     */
    public function requestRefund(
        string $businessId,
        string $paymentId,
        string $adminActorId,
        string $reason,
        ?CarbonImmutable $atUtc = null,
    ): SubscriptionPayment {
        if (trim($adminActorId) === '') {
            throw new SubscriptionException('Refund request requires an administrator actor ID.', 'ADMIN_ACTOR_REQUIRED', 403);
        }
        if (trim($reason) === '') {
            throw new SubscriptionException('Refund request requires a non-empty reason.', 'REASON_REQUIRED', 422);
        }

        return $this->ledger->withBusinessLock($businessId, function ($business, CarbonImmutable $nowUtc) use (
            $businessId,
            $paymentId,
            $adminActorId,
            $reason,
        ): SubscriptionPayment {
            $payment = SubscriptionPayment::query()
                ->where('id', $paymentId)
                ->where('business_id', $businessId)
                ->lockForUpdate()
                ->first();

            if (! $payment) {
                throw new SubscriptionException('Payment record not found.', 'PAYMENT_NOT_FOUND', 404);
            }

            $currentStatus = strtoupper((string) $payment->status);
            if ($currentStatus === SubscriptionPayment::STATUS_REFUND_REQUESTED) {
                return $payment;
            }

            if (! in_array($currentStatus, [SubscriptionPayment::STATUS_VERIFIED, SubscriptionPayment::STATUS_REFUND_FAILED], true)) {
                throw new SubscriptionException(
                    "Refund cannot be requested from payment status '{$currentStatus}'.",
                    'INVALID_TRANSITION',
                    409
                );
            }

            if ($payment->business_subscription_id !== null) {
                $sub = BusinessSubscription::query()->find($payment->business_subscription_id);
                if ($sub && strtoupper((string) $sub->status) !== BusinessSubscription::STATUS_CANCELLED) {
                    throw new SubscriptionException(
                        'Subscription must be cancelled before requesting a refund.',
                        'SUBSCRIPTION_NOT_CANCELLED',
                        409
                    );
                }
            }

            $payment->status = SubscriptionPayment::STATUS_REFUND_REQUESTED;
            $payment->save();

            $this->ledger->recordPaymentEvent(
                payment: $payment,
                fromStatus: $currentStatus,
                toStatus: SubscriptionPayment::STATUS_REFUND_REQUESTED,
                actorType: SubscriptionAuditLog::ACTOR_SUPERUSER,
                actorId: $adminActorId,
                reason: $reason,
                occurredAtUtc: $nowUtc,
            );

            $this->ledger->recordAudit(
                businessId: $businessId,
                eventType: 'PAYMENT_REFUND_REQUESTED',
                actorType: SubscriptionAuditLog::ACTOR_SUPERUSER,
                actorId: $adminActorId,
                businessSubscriptionId: $payment->business_subscription_id,
                paymentId: (string) $payment->id,
                reason: $reason,
                previousState: ['status' => $currentStatus],
                newState: ['status' => SubscriptionPayment::STATUS_REFUND_REQUESTED],
                occurredAtUtc: $nowUtc,
            );

            return $payment->fresh(['events']);
        }, $atUtc);
    }

    /**
     * D4 Step 3: Record that a requested refund is actively processing with gateway/reconciliation.
     */
    public function markRefundProcessing(
        string $businessId,
        string $paymentId,
        string $actorType,
        string $actorId,
        ?string $gatewayRefundReference = null,
        ?string $reason = null,
        ?CarbonImmutable $atUtc = null,
    ): SubscriptionPayment {
        if (trim($actorId) === '') {
            throw new SubscriptionException('Refund processing requires an actor ID.', 'INVALID_ACTOR', 422);
        }

        return $this->ledger->withBusinessLock($businessId, function ($business, CarbonImmutable $nowUtc) use (
            $businessId,
            $paymentId,
            $actorType,
            $actorId,
            $gatewayRefundReference,
            $reason,
        ): SubscriptionPayment {
            $payment = SubscriptionPayment::query()
                ->where('id', $paymentId)
                ->where('business_id', $businessId)
                ->lockForUpdate()
                ->first();

            if (! $payment) {
                throw new SubscriptionException('Payment record not found.', 'PAYMENT_NOT_FOUND', 404);
            }

            $currentStatus = strtoupper((string) $payment->status);
            if ($currentStatus === SubscriptionPayment::STATUS_REFUND_PROCESSING) {
                return $payment;
            }

            if ($currentStatus !== SubscriptionPayment::STATUS_REFUND_REQUESTED) {
                throw new SubscriptionException(
                    "Refund processing requires REFUND_REQUESTED status, got '{$currentStatus}'.",
                    'INVALID_TRANSITION',
                    409
                );
            }

            $normalizedGatewayRefundRef = $gatewayRefundReference !== null ? trim($gatewayRefundReference) : null;
            if ($normalizedGatewayRefundRef !== null && $normalizedGatewayRefundRef !== '') {
                $this->assertUniqueRefundReferenceLocked($payment, $normalizedGatewayRefundRef);
                $payment->refund_reference = $normalizedGatewayRefundRef;
            }

            $payment->status = SubscriptionPayment::STATUS_REFUND_PROCESSING;
            $payment->syncReferenceSlots();

            try {
                $payment->save();
            } catch (QueryException $e) {
                $mapped = SubscriptionPayment::mapUniqueConstraintException($e);
                if ($mapped !== null) {
                    throw $mapped;
                }

                throw $e;
            }

            $this->ledger->recordPaymentEvent(
                payment: $payment,
                fromStatus: $currentStatus,
                toStatus: SubscriptionPayment::STATUS_REFUND_PROCESSING,
                actorType: $actorType,
                actorId: $actorId,
                externalReference: $normalizedGatewayRefundRef !== '' ? $normalizedGatewayRefundRef : null,
                reason: $reason ?? 'Refund submitted for gateway processing',
                occurredAtUtc: $nowUtc,
            );

            return $payment->fresh(['events']);
        }, $atUtc);
    }

    /**
     * D4 Step 4: Mark payment REFUNDED only upon verified gateway confirmation or authorized reconciliation.
     */
    public function confirmRefund(
        string $businessId,
        string $paymentId,
        string $actorType,
        string $actorId,
        string $refundReference,
        ?string $reason = null,
        ?CarbonImmutable $atUtc = null,
    ): SubscriptionPayment {
        $normalizedActorType = strtoupper($actorType);
        if (! in_array($normalizedActorType, ['GATEWAY', SubscriptionAuditLog::ACTOR_SUPERUSER], true) || trim($actorId) === '') {
            throw new SubscriptionException(
                'Refund confirmation requires verified GATEWAY or authorized SUPERUSER actor.',
                'UNAUTHORIZED_REFUND_CONFIRMATION',
                403
            );
        }

        $normalizedRefundReference = trim($refundReference);
        if ($normalizedRefundReference === '') {
            throw new SubscriptionException(
                'Refund confirmation requires a verified refund reference.',
                'REFUND_REFERENCE_REQUIRED',
                422
            );
        }

        return $this->ledger->withBusinessLock($businessId, function ($business, CarbonImmutable $nowUtc) use (
            $businessId,
            $paymentId,
            $normalizedActorType,
            $actorId,
            $normalizedRefundReference,
            $reason,
        ): SubscriptionPayment {
            $payment = SubscriptionPayment::query()
                ->where('id', $paymentId)
                ->where('business_id', $businessId)
                ->lockForUpdate()
                ->first();

            if (! $payment) {
                throw new SubscriptionException('Payment record not found.', 'PAYMENT_NOT_FOUND', 404);
            }

            $currentStatus = strtoupper((string) $payment->status);
            if ($currentStatus === SubscriptionPayment::STATUS_REFUNDED) {
                $existingRefundRef = trim((string) ($payment->refund_reference ?? ''));
                if ($existingRefundRef !== '' && $existingRefundRef !== $normalizedRefundReference) {
                    throw new SubscriptionException(
                        "Payment '{$payment->id}' has already been refunded with a different refund reference.",
                        'REFUND_REFERENCE_CONFLICT',
                        409
                    );
                }

                return $payment;
            }

            if (! in_array($currentStatus, [
                SubscriptionPayment::STATUS_REFUND_REQUESTED,
                SubscriptionPayment::STATUS_REFUND_PROCESSING,
            ], true)) {
                throw new SubscriptionException(
                    "Refund confirmation requires REFUND_REQUESTED or REFUND_PROCESSING status, got '{$currentStatus}'.",
                    'INVALID_TRANSITION',
                    409
                );
            }

            $this->assertUniqueRefundReferenceLocked($payment, $normalizedRefundReference);

            $payment->status = SubscriptionPayment::STATUS_REFUNDED;
            $payment->refunded_at = $nowUtc;
            $payment->refund_reference = $normalizedRefundReference;
            $payment->syncReferenceSlots();

            try {
                $payment->save();
            } catch (QueryException $e) {
                $mapped = SubscriptionPayment::mapUniqueConstraintException($e);
                if ($mapped !== null) {
                    throw $mapped;
                }

                throw $e;
            }

            $this->ledger->recordPaymentEvent(
                payment: $payment,
                fromStatus: $currentStatus,
                toStatus: SubscriptionPayment::STATUS_REFUNDED,
                actorType: $normalizedActorType,
                actorId: $actorId,
                externalReference: $normalizedRefundReference,
                reason: $reason ?? 'Verified refund confirmation recorded',
                occurredAtUtc: $nowUtc,
            );

            $this->ledger->recordAudit(
                businessId: $businessId,
                eventType: 'PAYMENT_REFUND_CONFIRMED',
                actorType: $normalizedActorType,
                actorId: $actorId,
                businessSubscriptionId: $payment->business_subscription_id,
                paymentId: (string) $payment->id,
                reason: $reason ?? 'Verified refund confirmation recorded',
                previousState: ['status' => $currentStatus],
                newState: [
                    'status' => SubscriptionPayment::STATUS_REFUNDED,
                    'refund_reference' => $normalizedRefundReference,
                    'refunded_at' => $nowUtc->toIso8601String(),
                ],
                occurredAtUtc: $nowUtc,
            );

            return $payment->fresh(['events']);
        }, $atUtc);
    }

    private function assertUniqueRefundReferenceLocked(SubscriptionPayment $payment, string $normalizedRefundReference): void
    {
        $provider = strtoupper(trim((string) ($payment->gateway_provider ?? '')));

        $query = SubscriptionPayment::query()
            ->where('id', '!=', (string) $payment->id)
            ->where('refund_reference', $normalizedRefundReference)
            ->whereIn('status', SubscriptionPayment::REFUND_REFERENCE_ACTIVE_STATUSES);

        if ($provider !== '') {
            $query->where('gateway_provider', $provider);
        } else {
            $query->where(function ($sub): void {
                $sub->whereNull('gateway_provider')->orWhere('gateway_provider', '');
            });
        }

        if ($query->lockForUpdate()->exists()) {
            throw new SubscriptionException(
                "Refund reference '{$normalizedRefundReference}' has already been claimed by another payment.",
                'DUPLICATE_REFUND_REFERENCE',
                409
            );
        }
    }

    private function activatePrivateNowLocked(
        string $businessId,
        BusinessSubscription $privateSub,
        string $actorType,
        string $actorId,
        string $reason,
        CarbonImmutable $startsAtUtc,
        CarbonImmutable $nowUtc,
        ?string $relatedSubscriptionId = null,
    ): BusinessSubscription {
        // Pause all unused public queue items only when private activation actually occurs; queue_sequence untouched.
        $unusedPublicSubs = BusinessSubscription::query()
            ->where('business_id', $businessId)
            ->where('plan_visibility_snapshot', Plan::VISIBILITY_PUBLIC)
            ->where('status', BusinessSubscription::STATUS_UNUSED)
            ->orderBy('queue_sequence')
            ->lockForUpdate()
            ->get();

        foreach ($unusedPublicSubs as $unusedPublic) {
            $unusedPublic->status = BusinessSubscription::STATUS_PAUSED;
            $unusedPublic->paused_at = $nowUtc;
            $unusedPublic->remaining_seconds_at_pause = null;
            $unusedPublic->paused_by_subscription_id = (string) $privateSub->id;
            $unusedPublic->version = ((int) $unusedPublic->version) + 1;
            $unusedPublic->save();

            $this->ledger->recordAudit(
                businessId: $businessId,
                eventType: 'PUBLIC_QUEUE_ITEM_PAUSED',
                actorType: $actorType,
                actorId: $actorId,
                businessSubscriptionId: (string) $unusedPublic->id,
                relatedSubscriptionId: (string) $privateSub->id,
                reason: 'Unused public queue item paused upon private plan activation',
                previousState: ['status' => BusinessSubscription::STATUS_UNUSED, 'queue_sequence' => (int) $unusedPublic->queue_sequence],
                newState: ['status' => BusinessSubscription::STATUS_PAUSED, 'queue_sequence' => (int) $unusedPublic->queue_sequence],
                occurredAtUtc: $nowUtc,
            );
        }

        $prevPrivate = ['status' => $privateSub->status];
        $isPerpetual = $privateSub->isPerpetualSnapshot();
        $privateSub->status = BusinessSubscription::STATUS_ACTIVE;
        $privateSub->syncActiveSlot();
        $privateSub->activated_at = $nowUtc;
        $privateSub->starts_at = $startsAtUtc;
        $privateSub->expires_at = $isPerpetual
            ? null
            : $startsAtUtc->addSeconds((int) $privateSub->duration_seconds_snapshot);
        $privateSub->selected_by_actor_type = strtoupper($actorType);
        $privateSub->selected_by_actor_id = $actorId;
        $privateSub->source_channel = $actorType === SubscriptionAuditLog::ACTOR_SYSTEM
            ? BusinessSubscription::SOURCE_SYSTEM_EXPIRY
            : BusinessSubscription::SOURCE_SUPERUSER_ADMIN;
        $privateSub->version = ((int) $privateSub->version) + 1;
        $privateSub->save();

        $this->ledger->recordAudit(
            businessId: $businessId,
            eventType: $isPerpetual ? 'PERPETUAL_LICENSE_ACTIVATED' : 'PRIVATE_SUBSCRIPTION_ACTIVATED',
            actorType: $actorType,
            actorId: $actorId,
            businessSubscriptionId: (string) $privateSub->id,
            relatedSubscriptionId: $relatedSubscriptionId,
            reason: $reason,
            previousState: $prevPrivate,
            newState: [
                'status' => BusinessSubscription::STATUS_ACTIVE,
                'entitlement_mode' => $privateSub->entitlementMode(),
                'starts_at' => $privateSub->starts_at?->toIso8601String(),
                'expires_at' => $privateSub->expires_at?->toIso8601String(),
                'queue_sequence' => (int) $privateSub->queue_sequence,
            ],
            occurredAtUtc: $nowUtc,
        );

        $this->ledger->invalidateBusinessLicensesLocked(
            businessId: $businessId,
            actorType: $actorType,
            actorId: $actorId,
            reason: 'Private subscription activated; prior license invalidated',
            nowUtc: $nowUtc,
            auditEventType: 'LICENSE_INVALIDATED_ON_PRIVATE_ACTIVATION',
        );

        return $privateSub->fresh(['featureSnapshots', 'limitSnapshots']);
    }

    private function markExpiredLocked(string $businessId, BusinessSubscription $active, CarbonImmutable $nowUtc): void
    {
        $prev = [
            'status' => $active->status,
            'expires_at' => $active->expires_at?->toIso8601String(),
        ];

        $active->status = BusinessSubscription::STATUS_EXPIRED;
        $active->syncActiveSlot();
        $active->expired_at = $nowUtc;
        $active->version = ((int) $active->version) + 1;
        $active->save();

        $this->ledger->recordAudit(
            businessId: $businessId,
            eventType: 'SUBSCRIPTION_EXPIRED',
            actorType: SubscriptionAuditLog::ACTOR_SYSTEM,
            actorId: 'EXPIRY_ENGINE',
            businessSubscriptionId: (string) $active->id,
            reason: 'Natural elapsed-time expiry',
            previousState: $prev,
            newState: [
                'status' => BusinessSubscription::STATUS_EXPIRED,
                'expired_at' => $nowUtc->toIso8601String(),
            ],
            occurredAtUtc: $nowUtc,
        );

        $this->ledger->invalidateBusinessLicensesLocked(
            businessId: $businessId,
            actorType: SubscriptionAuditLog::ACTOR_SYSTEM,
            actorId: 'EXPIRY_ENGINE',
            reason: 'Active subscription naturally expired',
            nowUtc: $nowUtc,
            auditEventType: 'LICENSE_INVALIDATED_ON_EXPIRY',
            onlySubscriptionId: (string) $active->id,
        );
    }

    /**
     * Administratively suspend active subscription access for a business and invalidate active licenses.
     */
    public function suspendSubscription(
        string $businessId,
        string $adminActorId,
        string $reason,
        ?CarbonImmutable $atUtc = null,
    ): BusinessSubscription {
        if (trim($adminActorId) === '') {
            throw new SubscriptionException('Subscription suspension requires an administrator actor ID.', 'ADMIN_ACTOR_REQUIRED', 403);
        }
        if (trim($reason) === '') {
            throw new SubscriptionException('Subscription suspension requires a non-empty reason.', 'REASON_REQUIRED', 422);
        }

        return $this->ledger->withBusinessLock($businessId, function ($business, CarbonImmutable $nowUtc) use (
            $businessId,
            $adminActorId,
            $reason,
        ): BusinessSubscription {
            $alreadySuspended = BusinessSubscription::query()
                ->where('business_id', $businessId)
                ->where('status', BusinessSubscription::STATUS_SUSPENDED)
                ->lockForUpdate()
                ->first();

            if ($alreadySuspended) {
                $this->ledger->invalidateBusinessLicensesLocked(
                    businessId: $businessId,
                    actorType: SubscriptionAuditLog::ACTOR_SUPERUSER,
                    actorId: $adminActorId,
                    reason: "Subscription suspended: {$reason}",
                    nowUtc: $nowUtc,
                    auditEventType: 'LICENSE_INVALIDATED_ON_SUSPENSION',
                );

                return $alreadySuspended->fresh(['featureSnapshots', 'limitSnapshots']);
            }

            $this->processNaturalExpiryLocked($businessId, $nowUtc);

            $active = BusinessSubscription::query()
                ->where('active_business_id', $businessId)
                ->lockForUpdate()
                ->first();

            if (! $active) {
                throw new SubscriptionException(
                    'No active subscription found to suspend for this business.',
                    'NO_ACTIVE_SUBSCRIPTION',
                    409
                );
            }

            $prevState = [
                'status' => $active->status,
                'expires_at' => $active->expires_at?->toIso8601String(),
            ];

            $active->status = BusinessSubscription::STATUS_SUSPENDED;
            $active->syncActiveSlot();
            $active->switch_reason = $reason;
            $active->version = ((int) $active->version) + 1;
            $active->save();

            $this->ledger->recordAudit(
                businessId: $businessId,
                eventType: 'SUBSCRIPTION_SUSPENDED_ADMIN',
                actorType: SubscriptionAuditLog::ACTOR_SUPERUSER,
                actorId: $adminActorId,
                businessSubscriptionId: (string) $active->id,
                reason: $reason,
                previousState: $prevState,
                newState: [
                    'status' => BusinessSubscription::STATUS_SUSPENDED,
                    'suspended_at' => $nowUtc->toIso8601String(),
                    'expires_at' => $active->expires_at?->toIso8601String(),
                ],
                occurredAtUtc: $nowUtc,
            );

            $this->ledger->invalidateBusinessLicensesLocked(
                businessId: $businessId,
                actorType: SubscriptionAuditLog::ACTOR_SUPERUSER,
                actorId: $adminActorId,
                reason: "Subscription suspended: {$reason}",
                nowUtc: $nowUtc,
                auditEventType: 'LICENSE_INVALIDATED_ON_SUSPENSION',
            );

            return $active->fresh(['featureSnapshots', 'limitSnapshots']);
        }, $atUtc);
    }

    /**
     * Administratively restore a suspended subscription. Real elapsed time remains authoritative:
     * if expires_at elapsed during suspension, natural expiry advances immediately upon restoration.
     */
    public function restoreSubscription(
        string $businessId,
        string $adminActorId,
        string $reason,
        ?CarbonImmutable $atUtc = null,
    ): ?BusinessSubscription {
        if (trim($adminActorId) === '') {
            throw new SubscriptionException('Subscription restoration requires an administrator actor ID.', 'ADMIN_ACTOR_REQUIRED', 403);
        }
        if (trim($reason) === '') {
            throw new SubscriptionException('Subscription restoration requires a non-empty reason.', 'REASON_REQUIRED', 422);
        }

        return $this->ledger->withBusinessLock($businessId, function ($business, CarbonImmutable $nowUtc) use (
            $businessId,
            $adminActorId,
            $reason,
        ): ?BusinessSubscription {
            $suspended = BusinessSubscription::query()
                ->where('business_id', $businessId)
                ->where('status', BusinessSubscription::STATUS_SUSPENDED)
                ->lockForUpdate()
                ->first();

            if (! $suspended) {
                $active = BusinessSubscription::query()
                    ->where('active_business_id', $businessId)
                    ->lockForUpdate()
                    ->first();

                if ($active) {
                    return $active->fresh(['featureSnapshots', 'limitSnapshots']);
                }

                throw new SubscriptionException(
                    'No suspended subscription found for this business.',
                    'SUBSCRIPTION_NOT_SUSPENDED',
                    409
                );
            }

            $prevState = [
                'status' => $suspended->status,
                'expires_at' => $suspended->expires_at?->toIso8601String(),
            ];

            $suspended->status = BusinessSubscription::STATUS_ACTIVE;
            $suspended->syncActiveSlot();
            $suspended->switch_reason = $reason;
            $suspended->version = ((int) $suspended->version) + 1;
            $suspended->save();

            $this->ledger->recordAudit(
                businessId: $businessId,
                eventType: 'SUBSCRIPTION_RESTORED_ADMIN',
                actorType: SubscriptionAuditLog::ACTOR_SUPERUSER,
                actorId: $adminActorId,
                businessSubscriptionId: (string) $suspended->id,
                reason: $reason,
                previousState: $prevState,
                newState: [
                    'status' => BusinessSubscription::STATUS_ACTIVE,
                    'restored_at' => $nowUtc->toIso8601String(),
                    'expires_at' => $suspended->expires_at?->toIso8601String(),
                ],
                occurredAtUtc: $nowUtc,
            );

            // Real elapsed time applies: if expires_at elapsed while suspended, settle expiry & queued plans now.
            $effective = $this->processNaturalExpiryLocked($businessId, $nowUtc);

            return $effective?->fresh(['featureSnapshots', 'limitSnapshots']);
        }, $atUtc);
    }

    private function activateNextQueuedPublicLocked(
        string $businessId,
        BusinessSubscription $preceding,
        CarbonImmutable $nowUtc,
    ): ?BusinessSubscription {
        $next = BusinessSubscription::query()
            ->where('business_id', $businessId)
            ->where('plan_visibility_snapshot', Plan::VISIBILITY_PUBLIC)
            ->where('status', BusinessSubscription::STATUS_UNUSED)
            ->orderBy('queue_sequence')
            ->lockForUpdate()
            ->first();

        if (! $next) {
            return null;
        }

        $activationBase = ($preceding->expires_at !== null && $preceding->expires_at->lte($nowUtc))
            ? $preceding->expires_at
            : $nowUtc;

        $prev = ['status' => $next->status, 'queue_sequence' => (int) $next->queue_sequence];
        $next->status = BusinessSubscription::STATUS_ACTIVE;
        $next->syncActiveSlot();
        $next->activated_at = $nowUtc;
        $next->starts_at = $activationBase;
        $next->expires_at = $activationBase->addSeconds((int) $next->duration_seconds_snapshot);
        $next->selected_by_actor_type = SubscriptionAuditLog::ACTOR_SYSTEM;
        $next->selected_by_actor_id = 'EXPIRY_ENGINE';
        $next->source_channel = BusinessSubscription::SOURCE_SYSTEM_EXPIRY;
        $next->version = ((int) $next->version) + 1;
        $next->save();

        $this->ledger->recordAudit(
            businessId: $businessId,
            eventType: 'SUBSCRIPTION_AUTO_ACTIVATED_ON_EXPIRY',
            actorType: SubscriptionAuditLog::ACTOR_SYSTEM,
            actorId: 'EXPIRY_ENGINE',
            businessSubscriptionId: (string) $next->id,
            relatedSubscriptionId: (string) $preceding->id,
            reason: 'Automatic activation of next queued public subscription',
            previousState: $prev,
            newState: [
                'status' => BusinessSubscription::STATUS_ACTIVE,
                'starts_at' => $next->starts_at?->toIso8601String(),
                'expires_at' => $next->expires_at?->toIso8601String(),
                'queue_sequence' => (int) $next->queue_sequence,
            ],
            occurredAtUtc: $nowUtc,
        );

        return $next;
    }

    private function resumePausedPublicQueueLocked(
        string $businessId,
        BusinessSubscription $privateSub,
        CarbonImmutable $nowUtc,
        ?string $actorId = null,
    ): ?BusinessSubscription {
        $pausedSubs = BusinessSubscription::query()
            ->where('business_id', $businessId)
            ->where('plan_visibility_snapshot', Plan::VISIBILITY_PUBLIC)
            ->where('status', BusinessSubscription::STATUS_PAUSED)
            ->where('paused_by_subscription_id', (string) $privateSub->id)
            ->orderBy('queue_sequence')
            ->lockForUpdate()
            ->get();

        foreach ($pausedSubs as $item) {
            $item->status = BusinessSubscription::STATUS_UNUSED;
            $item->resumed_at = $nowUtc;
            $item->remaining_seconds_at_pause = null;
            $item->paused_by_subscription_id = null;
            $item->version = ((int) $item->version) + 1;
            $item->save();

            $this->ledger->recordAudit(
                businessId: $businessId,
                eventType: 'PUBLIC_QUEUE_ITEM_RESUMED',
                actorType: $actorId !== null ? SubscriptionAuditLog::ACTOR_SUPERUSER : SubscriptionAuditLog::ACTOR_SYSTEM,
                actorId: $actorId ?? 'EXPIRY_ENGINE',
                businessSubscriptionId: (string) $item->id,
                relatedSubscriptionId: (string) $privateSub->id,
                reason: 'Restored paused unused public queue item after private plan ended',
                previousState: ['status' => BusinessSubscription::STATUS_PAUSED, 'queue_sequence' => (int) $item->queue_sequence],
                newState: ['status' => BusinessSubscription::STATUS_UNUSED, 'queue_sequence' => (int) $item->queue_sequence],
                occurredAtUtc: $nowUtc,
            );
        }

        return $this->activateNextQueuedPublicLocked($businessId, $privateSub, $nowUtc);
    }
}
