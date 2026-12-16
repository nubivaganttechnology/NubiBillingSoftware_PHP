<?php

namespace App\Services\Subscription;

use App\Exceptions\SubscriptionException;
use App\Models\Business;
use App\Models\BusinessLicenseToken;
use App\Models\SubscriptionAuditLog;
use App\Models\SubscriptionPayment;
use App\Models\SubscriptionPaymentEvent;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Append-only writer and business-lock coordinator for subscription transitions.
 */
class SubscriptionLedgerService
{
    /**
     * Execute a callback inside a transaction while row-locking the target business.
     *
     * @template T
     *
     * @param  callable(Business, CarbonImmutable): T  $callback
     * @return T
     */
    public function withBusinessLock(string $businessId, callable $callback, ?CarbonImmutable $atUtc = null): mixed
    {
        $nowUtc = ($atUtc ?? CarbonImmutable::now('UTC'))->utc();

        return DB::transaction(function () use ($businessId, $callback, $nowUtc): mixed {
            $business = Business::query()
                ->where('id', $businessId)
                ->where('is_deleted', 0)
                ->lockForUpdate()
                ->first();

            if (! $business) {
                throw new SubscriptionException(
                    "Business '{$businessId}' was not found or is inactive.",
                    'BUSINESS_NOT_FOUND',
                    404
                );
            }

            return $callback($business, $nowUtc);
        }, 3);
    }

    /**
     * Append an immutable subscription audit record.
     *
     * @param  array<string, mixed>|null  $previousState
     * @param  array<string, mixed>|null  $newState
     */
    public function recordAudit(
        string $businessId,
        string $eventType,
        string $actorType,
        ?string $actorId = null,
        ?string $businessSubscriptionId = null,
        ?string $relatedSubscriptionId = null,
        ?string $paymentId = null,
        ?string $reason = null,
        ?array $previousState = null,
        ?array $newState = null,
        ?string $ipAddress = null,
        ?CarbonImmutable $occurredAtUtc = null,
    ): SubscriptionAuditLog {
        $timestamp = ($occurredAtUtc ?? CarbonImmutable::now('UTC'))->utc();

        return SubscriptionAuditLog::create([
            'event_uuid' => (string) Str::uuid(),
            'business_id' => $businessId,
            'business_subscription_id' => $businessSubscriptionId,
            'related_subscription_id' => $relatedSubscriptionId,
            'payment_id' => $paymentId,
            'event_type' => strtoupper($eventType),
            'actor_type' => strtoupper($actorType),
            'actor_id' => $actorId,
            'reason' => $reason,
            'previous_state' => $previousState,
            'new_state' => $newState,
            'ip_address' => $ipAddress,
            'created_at' => $timestamp,
        ]);
    }

    /**
     * Append an immutable payment transition event.
     *
     * @param  array<string, mixed>|null  $payload
     */
    public function recordPaymentEvent(
        SubscriptionPayment $payment,
        ?string $fromStatus,
        string $toStatus,
        string $actorType,
        ?string $actorId = null,
        ?string $externalReference = null,
        ?string $reason = null,
        ?array $payload = null,
        ?CarbonImmutable $occurredAtUtc = null,
    ): SubscriptionPaymentEvent {
        $timestamp = ($occurredAtUtc ?? CarbonImmutable::now('UTC'))->utc();

        return SubscriptionPaymentEvent::create([
            'event_uuid' => (string) Str::uuid(),
            'payment_id' => (string) $payment->id,
            'business_id' => (string) $payment->business_id,
            'from_status' => $fromStatus !== null ? strtoupper($fromStatus) : null,
            'to_status' => strtoupper($toStatus),
            'actor_type' => strtoupper($actorType),
            'actor_id' => $actorId,
            'external_reference' => $externalReference,
            'reason' => $reason,
            'payload' => $payload,
            'occurred_at' => $timestamp,
            'created_at' => $timestamp,
        ]);
    }

    /**
     * Invalidate all active and superseded license tokens for a business while locked.
     * Explicitly transitions tokens to EXPIRED or INVALIDATED without overwriting
     * permanent REVOKED records, ensuring superseded pre-suspension/switch tokens
     * cannot refresh later.
     */
    public function invalidateBusinessLicensesLocked(
        string $businessId,
        string $actorType,
        string $actorId,
        string $reason,
        CarbonImmutable $nowUtc,
        string $auditEventType = 'LICENSE_TOKEN_VERSION_INVALIDATED',
        ?string $onlySubscriptionId = null,
    ): int {
        $targetState = strtoupper($auditEventType) === 'LICENSE_INVALIDATED_ON_EXPIRY'
            ? BusinessLicenseToken::STATE_EXPIRED
            : BusinessLicenseToken::STATE_INVALIDATED;

        $query = BusinessLicenseToken::query()
            ->where('business_id', $businessId)
            ->whereIn('lifecycle_state', [
                BusinessLicenseToken::STATE_ACTIVE,
                BusinessLicenseToken::STATE_SUPERSEDED,
            ])
            ->lockForUpdate();

        if ($onlySubscriptionId !== null) {
            $query->where('business_subscription_id', $onlySubscriptionId);
        }

        $tokens = $query->get();

        foreach ($tokens as $token) {
            $prevLifecycle = $token->lifecycleState();
            $prevRevokedAt = $token->revoked_at?->toIso8601String();
            $token->lifecycle_state = $targetState;
            $token->revoked_at = $token->revoked_at ?? $nowUtc;
            $token->revoked_by = $actorId;
            $token->revocation_reason = $reason;
            $token->save();

            $this->recordAudit(
                businessId: $businessId,
                eventType: $auditEventType,
                actorType: $actorType,
                actorId: $actorId,
                businessSubscriptionId: $token->business_subscription_id,
                reason: $reason,
                previousState: [
                    'license_id' => (string) $token->id,
                    'token_version' => (int) $token->token_version,
                    'lifecycle_state' => $prevLifecycle,
                    'revoked_at' => $prevRevokedAt,
                ],
                newState: [
                    'license_id' => (string) $token->id,
                    'token_version' => (int) $token->token_version,
                    'lifecycle_state' => $targetState,
                    'revoked_at' => $token->revoked_at?->toIso8601String(),
                ],
                occurredAtUtc: $nowUtc,
            );
        }

        return $tokens->count();
    }
}
