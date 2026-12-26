<?php

namespace App\Services\Subscription\Gateway;

use App\Exceptions\SubscriptionException;
use App\Models\GatewayWebhookEvent as GatewayWebhookEventRecord;
use App\Models\PaymentGatewayConfig;
use App\Models\SubscriptionAuditLog;
use App\Models\SubscriptionPayment;
use App\Models\SubscriptionPaymentAttempt;
use App\Services\Subscription\SubscriptionLedgerService;
use App\Services\Subscription\SubscriptionNotificationService;
use App\Services\Subscription\SubscriptionPurchaseService;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use ReflectionMethod;
use Throwable;

/**
 * Coordinates gateway-agnostic public subscription purchases across primary (Paytm)
 * and fallback (Razorpay) gateways with reconciliation-first timeout safety and
 * signed webhook verification.
 */
class SubscriptionGatewayOrchestrator
{
    public function __construct(
        private readonly GatewayRegistryService $registry,
        private readonly SubscriptionPurchaseService $purchases,
        private readonly SubscriptionLedgerService $ledger,
    ) {}

    /**
     * Initiate or resume an idempotent online payment checkout for a public subscription plan.
     *
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    public function initiateCheckout(
        string $businessId,
        int $planId,
        string $actorId,
        ?string $idempotencyKey = null,
        array $context = [],
        ?CarbonImmutable $atUtc = null,
    ): array {
        $enabledProviders = $this->registry->orderedEnabledProviders();
        if ($enabledProviders === []) {
            throw new SubscriptionException(
                'Online payments are temporarily unavailable because all configured payment gateways are disabled. Please try again later or contact support.',
                'PAYMENT_GATEWAYS_UNAVAILABLE',
                503
            );
        }

        $primaryProvider = $enabledProviders[0];

        $checkoutState = $this->ledger->withBusinessLock($businessId, function ($business, CarbonImmutable $nowUtc) use (
            $businessId,
            $planId,
            $actorId,
            $primaryProvider,
            $enabledProviders,
            $idempotencyKey,
        ): array {
            $payment = $this->purchases->initiatePublicPurchaseLocked(
                businessId: $businessId,
                planId: $planId,
                actorType: SubscriptionAuditLog::ACTOR_OWNER,
                actorId: $actorId,
                gatewayProvider: $primaryProvider,
                nowUtc: $nowUtc,
                idempotencyKey: $idempotencyKey,
                metadata: [
                    'channel' => 'ONLINE_CHECKOUT',
                    'enabled_gateways_snapshot' => $enabledProviders,
                ],
            );

            $lockedPayment = SubscriptionPayment::query()
                ->where('id', (string) $payment->id)
                ->lockForUpdate()
                ->firstOrFail();

            $paymentStatus = strtoupper((string) $lockedPayment->status);
            if ($paymentStatus === SubscriptionPayment::STATUS_VERIFIED) {
                return [
                    'action' => 'return',
                    'result' => [
                        'payment' => $lockedPayment->fresh(['attempts', 'events']),
                        'subscription' => $lockedPayment->subscription?->fresh(['featureSnapshots', 'limitSnapshots']),
                        'checkout' => null,
                        'fallback_used' => false,
                        'idempotent_replay' => true,
                    ],
                ];
            }

            if (in_array($paymentStatus, [
                SubscriptionPayment::STATUS_FAILED,
                SubscriptionPayment::STATUS_CANCELLED,
                SubscriptionPayment::STATUS_REFUNDED,
            ], true)) {
                throw new SubscriptionException(
                    "Payment '{$lockedPayment->id}' is already in terminal status '{$lockedPayment->status}' for this idempotency key.",
                    'PAYMENT_TERMINAL_FOR_IDEMPOTENCY_KEY',
                    409,
                    ['payment_id' => (string) $lockedPayment->id, 'payment_status' => $lockedPayment->status]
                );
            }

            $existingAttempts = $this->loadLockedPaymentAttempts((string) $lockedPayment->id);
            $latestAttempt = $existingAttempts->last();
            if ($latestAttempt) {
                if ($latestAttempt->attempt_status === SubscriptionPaymentAttempt::STATUS_INITIATED) {
                    if ($latestAttempt->external_order_id !== null) {
                        return [
                            'action' => 'return',
                            'result' => $this->buildCheckoutReplayResult(
                                payment: $lockedPayment,
                                attempt: $latestAttempt,
                                fallbackUsed: $existingAttempts->count() > 1,
                            ),
                        ];
                    }

                    throw new SubscriptionException(
                        'A checkout attempt is already in progress for this idempotency key. Please wait briefly and retry.',
                        'CHECKOUT_IN_PROGRESS',
                        409,
                        ['payment_id' => (string) $lockedPayment->id, 'attempt_id' => (string) $latestAttempt->id]
                    );
                }

                if ($latestAttempt->is_ambiguous || $latestAttempt->attempt_status === SubscriptionPaymentAttempt::STATUS_TIMED_OUT) {
                    return [
                        'action' => 'reconcile',
                        'payment' => $lockedPayment,
                        'attempt' => $latestAttempt,
                    ];
                }
            }

            $attempt1 = $this->createAttemptLocked($lockedPayment, $primaryProvider, $nowUtc);

            return [
                'action' => 'create_order',
                'payment' => $lockedPayment,
                'attempt' => $attempt1,
            ];
        }, $atUtc);

        if ($checkoutState['action'] === 'return') {
            return $checkoutState['result'];
        }

        /** @var SubscriptionPayment $payment */
        $payment = $checkoutState['payment'];
        /** @var SubscriptionPaymentAttempt $attempt1 */
        $attempt1 = $checkoutState['attempt'];

        if ($checkoutState['action'] === 'reconcile') {
            return $this->reconcileAttemptOutcome($payment, $attempt1, $enabledProviders, $actorId, $context, $atUtc);
        }

        // External gateway HTTP call occurs strictly outside database transactions.
        $adapter1 = $this->registry->adapterFor($primaryProvider);
        $orderResult1 = $adapter1->createOrder($payment, $attempt1->gateway_idempotency_key, array_merge($context, [
            'attempt_number' => $attempt1->attempt_number,
        ]));

        $attempt1 = $this->recordAttemptOrderResult($payment, $attempt1, $orderResult1, $atUtc);

        if ($orderResult1->succeeded) {
            return [
                'payment' => $payment->fresh(['attempts', 'events']),
                'subscription' => $payment->subscription?->fresh(['featureSnapshots', 'limitSnapshots']),
                'checkout' => $orderResult1->checkoutPayload,
                'fallback_used' => false,
                'idempotent_replay' => false,
            ];
        }

        // Timeout or ambiguous primary outcome: ALWAYS reconcile primary gateway first before ever creating a fallback charge.
        if ($orderResult1->isAmbiguous
            || $orderResult1->failureClassification === SubscriptionPaymentAttempt::FAILURE_GATEWAY_TIMEOUT
            || $orderResult1->failureClassification === SubscriptionPaymentAttempt::FAILURE_AMBIGUOUS_OUTCOME) {
            return $this->reconcileAttemptOutcome($payment, $attempt1, $enabledProviders, $actorId, $context, $atUtc);
        }

        // Customer declines must never trigger automatic fallback.
        if ($orderResult1->failureClassification === SubscriptionPaymentAttempt::FAILURE_CUSTOMER_DECLINED) {
            $this->purchases->recordPaymentFailure(
                businessId: $businessId,
                paymentId: (string) $payment->id,
                failureReason: $orderResult1->errorMessage ?? 'Payment declined by customer or issuer',
                actorType: SubscriptionAuditLog::ACTOR_GATEWAY,
                actorId: $primaryProvider,
                externalReference: $orderResult1->externalOrderId,
                atUtc: $atUtc,
            );

            throw new SubscriptionException(
                $orderResult1->errorMessage ?? 'Payment was declined by customer or issuer.',
                'PAYMENT_CUSTOMER_DECLINED',
                402,
                ['payment_id' => (string) $payment->id, 'gateway' => $primaryProvider, 'fallback_attempted' => false]
            );
        }

        // Confirmed non-ambiguous technical failure/outage on primary -> attempt fallback if another gateway is enabled.
        $fallbackProvider = $this->findNextFallbackProvider($enabledProviders, [$primaryProvider]);
        if ($fallbackProvider !== null) {
            return $this->attemptFallbackGateway(
                payment: $payment,
                failedAttempt: $attempt1,
                fallbackProvider: $fallbackProvider,
                actorId: $actorId,
                context: $context,
                primaryFailureReason: $orderResult1->errorMessage ?? 'Primary gateway unavailable',
                atUtc: $atUtc,
            );
        }

        $this->purchases->recordPaymentFailure(
            businessId: $businessId,
            paymentId: (string) $payment->id,
            failureReason: $orderResult1->errorMessage ?? 'Primary payment gateway unavailable',
            actorType: SubscriptionAuditLog::ACTOR_GATEWAY,
            actorId: $primaryProvider,
            externalReference: $orderResult1->externalOrderId,
            atUtc: $atUtc,
        );

        throw new SubscriptionException(
            $orderResult1->errorMessage ?? 'Payment gateway failed to initiate payment.',
            $orderResult1->errorCode ?? 'GATEWAY_INITIATION_FAILED',
            502,
            ['payment_id' => (string) $payment->id, 'gateway' => $primaryProvider, 'fallback_attempted' => false]
        );
    }

    /**
     * Reconcile an initiated or ambiguous payment with the external gateway.
     *
     * @return array<string, mixed>
     */
    public function reconcilePayment(
        string $businessId,
        string $paymentId,
        string $actorType,
        string $actorId,
        ?CarbonImmutable $atUtc = null,
    ): array {
        $payment = SubscriptionPayment::query()
            ->where('id', $paymentId)
            ->where('business_id', $businessId)
            ->first();

        if (! $payment) {
            throw new SubscriptionException('Payment record not found.', 'PAYMENT_NOT_FOUND', 404);
        }

        if (strtoupper((string) $payment->status) !== SubscriptionPayment::STATUS_INITIATED) {
            return [
                'payment' => $payment->fresh(['attempts', 'events']),
                'subscription' => $payment->subscription?->fresh(['featureSnapshots', 'limitSnapshots']),
                'reconciled' => false,
                'status' => $payment->status,
            ];
        }

        $latestAttempt = SubscriptionPaymentAttempt::query()
            ->where('subscription_payment_id', (string) $payment->id)
            ->orderByDesc('attempt_number')
            ->first();

        if (! $latestAttempt) {
            throw new SubscriptionException(
                'No gateway attempt exists to reconcile for this payment.',
                'NO_GATEWAY_ATTEMPT',
                409
            );
        }

        $adapter = $this->registry->adapterFor($latestAttempt->gateway_provider);
        $statusResult = $adapter->fetchTransactionStatus($payment, $latestAttempt);

        return $this->applyStatusResult($payment, $latestAttempt, $statusResult, $actorType, $actorId, $atUtc);
    }

    /**
     * Reconcile stale INITIATED online payments against their payment gateways.
     *
     * Recovers payments where customer UPI/card capture completed on the gateway
     * while the client disconnected or a gateway webhook delivery was delayed/missed.
     *
     * @return array{scanned: int, verified: int, failed: int, pending: int, errors: int}
     */
    public function reconcilePendingPayments(
        int $olderThanSeconds = 60,
        int $limit = 50,
        ?CarbonImmutable $atUtc = null,
    ): array {
        $nowUtc = ($atUtc ?? CarbonImmutable::now('UTC'))->utc();
        $cutoffUtc = $nowUtc->subSeconds(max(0, $olderThanSeconds));

        $payments = SubscriptionPayment::query()
            ->where('status', SubscriptionPayment::STATUS_INITIATED)
            ->whereIn('gateway_provider', [
                PaymentGatewayConfig::PROVIDER_RAZORPAY,
                PaymentGatewayConfig::PROVIDER_PAYTM,
            ])
            ->where('created_at', '<=', $cutoffUtc)
            ->whereHas('attempts', function ($query): void {
                $query->whereNotNull('external_order_id')
                    ->where('external_order_id', '!=', '');
            })
            ->orderBy('created_at')
            ->limit(max(1, $limit))
            ->get();

        $scanned = 0;
        $verified = 0;
        $failed = 0;
        $pending = 0;
        $errors = 0;

        foreach ($payments as $payment) {
            $scanned++;
            try {
                $result = $this->reconcilePayment(
                    businessId: (string) $payment->business_id,
                    paymentId: (string) $payment->id,
                    actorType: SubscriptionAuditLog::ACTOR_SYSTEM,
                    actorId: 'CRON_RECONCILE',
                    atUtc: $atUtc,
                );

                $status = strtoupper((string) ($result['status'] ?? ''));
                $didReconcile = (bool) ($result['reconciled'] ?? false);

                if ($status === SubscriptionPayment::STATUS_VERIFIED && $didReconcile) {
                    $verified++;
                    if (isset($result['subscription']) && $result['subscription'] !== null) {
                        try {
                            app(SubscriptionNotificationService::class)->notifySubscriptionActivated(
                                $result['subscription'],
                                'Online payment reconciled'
                            );
                        } catch (Throwable) {
                            // Non-critical notification failure must never abort reconciliation.
                        }
                    }
                } elseif ($status === SubscriptionPayment::STATUS_FAILED && $didReconcile) {
                    $failed++;
                } else {
                    $pending++;
                }
            } catch (Throwable) {
                $errors++;
            }
        }

        return [
            'scanned' => $scanned,
            'verified' => $verified,
            'failed' => $failed,
            'pending' => $pending,
            'errors' => $errors,
        ];
    }

    /**
     * Verify signature, verify transaction ownership & amount, and apply webhook idempotently.
     *
     * @param  array<string, string|array<int, string>|null>  $headers
     * @return array<string, mixed>
     */
    public function handleWebhook(
        string $provider,
        string $rawBody,
        array $headers,
        ?CarbonImmutable $atUtc = null,
    ): array {
        $adapter = $this->registry->adapterFor($provider);

        if (! $adapter->verifyWebhookSignature($rawBody, $headers)) {
            throw new SubscriptionException(
                'Webhook signature verification failed.',
                'INVALID_WEBHOOK_SIGNATURE',
                401
            );
        }

        $payload = $this->decodeWebhookPayload($adapter, $rawBody, $headers);
        if (! is_array($payload)) {
            throw new SubscriptionException('Webhook payload must be a valid supported format.', 'INVALID_WEBHOOK_PAYLOAD', 400);
        }

        $payloadSha256 = $this->canonicalWebhookPayloadSha256($payload);
        $event = $this->parseAdapterWebhook($adapter, $payload, $headers);
        $gatewayEventId = $event->gatewayEventId !== null && trim($event->gatewayEventId) !== ''
            ? trim($event->gatewayEventId)
            : 'sha256:'.$payloadSha256;
        $eventIdSource = $event->gatewayEventId !== null && trim($event->gatewayEventId) !== ''
            ? ($event->eventIdSource ?? GatewayWebhookEventRecord::SOURCE_PROVIDER_HEADER)
            : GatewayWebhookEventRecord::SOURCE_PAYLOAD_SHA256_FALLBACK;
        $eventType = $event->eventType !== null && trim($event->eventType) !== ''
            ? substr(trim($event->eventType), 0, 100)
            : $event->status;

        if ($event->externalOrderId === null || trim($event->externalOrderId) === '') {
            throw new SubscriptionException(
                'Webhook payload must include a gateway order reference.',
                'WEBHOOK_ORDER_ID_REQUIRED',
                422
            );
        }

        $matchingAttempts = SubscriptionPaymentAttempt::query()
            ->where('gateway_provider', $event->provider)
            ->where('external_order_id', trim($event->externalOrderId))
            ->get();

        if ($matchingAttempts->count() > 1) {
            throw new SubscriptionException(
                'Webhook order reference matched multiple payment attempts and cannot be resolved safely.',
                'AMBIGUOUS_WEBHOOK_ATTEMPT',
                409
            );
        }

        $attempt = $matchingAttempts->first();
        if (! $attempt) {
            throw new SubscriptionException(
                'No matching gateway payment attempt found for webhook.',
                'WEBHOOK_ATTEMPT_NOT_FOUND',
                404
            );
        }

        $payment = SubscriptionPayment::query()->find($attempt->subscription_payment_id);
        if (! $payment) {
            throw new SubscriptionException('Associated subscription payment not found.', 'PAYMENT_NOT_FOUND', 404);
        }

        $inboxEnabled = Schema::hasTable('gateway_webhook_events');
        $precheckInbox = $inboxEnabled
            ? GatewayWebhookEventRecord::query()
                ->where('gateway_provider', $event->provider)
                ->where('gateway_event_id', $gatewayEventId)
                ->first()
            : null;

        $skipPreValidation = $precheckInbox !== null
            && (
                ! hash_equals((string) $precheckInbox->payload_sha256, $payloadSha256)
                || in_array((string) $precheckInbox->processing_status, [
                    GatewayWebhookEventRecord::STATUS_COMPLETED,
                    GatewayWebhookEventRecord::STATUS_CONFLICT,
                ], true)
            );

        if (! $skipPreValidation) {
            $this->validateWebhookPaymentAndAmounts($attempt, $payment, $event);
        }

        $claimedEventId = null;
        if ($inboxEnabled && $precheckInbox === null) {
            $claimedEventId = $this->tryClaimWebhookEvent(
                provider: $event->provider,
                gatewayEventId: $gatewayEventId,
                eventIdSource: $eventIdSource,
                eventType: $eventType,
                externalOrderId: trim($event->externalOrderId),
                externalTransactionId: $event->externalTransactionId,
                payment: $payment,
                payloadSha256: $payloadSha256,
                nowUtc: ($atUtc ?? CarbonImmutable::now('UTC'))->utc(),
            );
        }

        try {
            $txResult = $this->ledger->withBusinessLock((string) $payment->business_id, function ($business, CarbonImmutable $nowUtc) use (
                $payment,
                $attempt,
                $event,
                $inboxEnabled,
                $gatewayEventId,
                $payloadSha256,
            ): array {
                $lockedPayment = SubscriptionPayment::query()->where('id', (string) $payment->id)->lockForUpdate()->firstOrFail();
                $attempts = $this->loadLockedPaymentAttempts((string) $lockedPayment->id);
                $lockedAttempt = $attempts->firstWhere('id', (string) $attempt->id)
                    ?? SubscriptionPaymentAttempt::query()->where('id', (string) $attempt->id)->lockForUpdate()->firstOrFail();

                $lockedEvent = null;
                if ($inboxEnabled) {
                    $lockedEvent = GatewayWebhookEventRecord::query()
                        ->where('gateway_provider', $event->provider)
                        ->where('gateway_event_id', $gatewayEventId)
                        ->lockForUpdate()
                        ->first();

                    if ($lockedEvent !== null && $lockedEvent->id !== null) {
                        $isFreshPreClaim = (string) $lockedEvent->processing_status === GatewayWebhookEventRecord::STATUS_PROCESSING
                            && (int) $lockedEvent->delivery_count === 1
                            && $lockedEvent->processed_at === null
                            && hash_equals((string) $lockedEvent->payload_sha256, $payloadSha256);

                        if (! hash_equals((string) $lockedEvent->payload_sha256, $payloadSha256)) {
                            return $this->recordWebhookPayloadConflictLocked(
                                lockedEvent: $lockedEvent,
                                lockedPayment: $lockedPayment,
                                event: $event,
                                incomingPayloadSha256: $payloadSha256,
                                nowUtc: $nowUtc,
                            );
                        }

                        if (in_array((string) $lockedEvent->processing_status, [
                            GatewayWebhookEventRecord::STATUS_COMPLETED,
                            GatewayWebhookEventRecord::STATUS_CONFLICT,
                        ], true)) {
                            $lockedEvent->delivery_count = ((int) $lockedEvent->delivery_count) + 1;
                            $lockedEvent->last_seen_at = $nowUtc;
                            $lockedEvent->save();

                            return [
                                'processed' => false,
                                'idempotent_replay' => true,
                                'event_id' => $gatewayEventId,
                                'payment' => $lockedPayment->fresh(['attempts', 'events']),
                                'subscription' => $lockedPayment->subscription?->fresh(['featureSnapshots', 'limitSnapshots']),
                            ];
                        }

                        if (! $isFreshPreClaim) {
                            $this->validateWebhookPaymentAndAmounts($lockedAttempt, $lockedPayment, $event);
                            $lockedEvent->delivery_count = ((int) $lockedEvent->delivery_count) + 1;
                            $lockedEvent->last_seen_at = $nowUtc;
                            $lockedEvent->processing_status = GatewayWebhookEventRecord::STATUS_PROCESSING;
                            $lockedEvent->response_code = null;
                            $lockedEvent->response_summary = null;
                            $lockedEvent->save();
                        }
                    }
                }

                $outcome = $this->processLockedWebhookEvent(
                    lockedPayment: $lockedPayment,
                    attempts: $attempts,
                    lockedAttempt: $lockedAttempt,
                    event: $event,
                    nowUtc: $nowUtc,
                );

                if ($lockedEvent !== null) {
                    $conflict = is_array($outcome['__conflict_exception'] ?? null) ? $outcome['__conflict_exception'] : null;
                    $lockedEvent->processing_status = $conflict !== null
                        ? GatewayWebhookEventRecord::STATUS_CONFLICT
                        : GatewayWebhookEventRecord::STATUS_COMPLETED;
                    $lockedEvent->http_status = $conflict !== null ? (int) ($conflict['status'] ?? 409) : 200;
                    $lockedEvent->response_code = $conflict !== null
                        ? (string) ($conflict['code'] ?? 'WEBHOOK_CONFLICT')
                        : (! empty($outcome['idempotent_replay']) ? 'IDEMPOTENT_REPLAY' : 'WEBHOOK_PROCESSED');
                    $lockedEvent->response_summary = substr(
                        $conflict !== null
                            ? (string) ($conflict['message'] ?? 'Webhook conflict recorded.')
                            : (! empty($outcome['superseded_attempt'])
                                ? 'Superseded attempt webhook recorded.'
                                : 'Webhook processed cleanly.'),
                        0,
                        255
                    );
                    $lockedEvent->external_transaction_id = $lockedEvent->external_transaction_id ?? $event->externalTransactionId;
                    $lockedEvent->processed_at = $nowUtc;
                    $lockedEvent->save();
                    $outcome['event_id'] = $gatewayEventId;
                }

                return $outcome;
            }, $atUtc);
        } catch (Throwable $e) {
            if ($inboxEnabled) {
                $this->markWebhookEventFailed($event->provider, $gatewayEventId, $claimedEventId, $e);
            }
            throw $e;
        }

        $this->throwIfConflictException($txResult);

        return $txResult;
    }

    /**
     * @return array<string, mixed>
     */
    private function processLockedWebhookEvent(
        SubscriptionPayment $lockedPayment,
        Collection $attempts,
        SubscriptionPaymentAttempt $lockedAttempt,
        GatewayWebhookEvent $event,
        CarbonImmutable $nowUtc,
    ): array {
        $currentStatus = strtoupper((string) $lockedPayment->status);
        $isSuperseded = $this->isAttemptSuperseded($attempts, $lockedAttempt);

        // Already verified payment: allow exact idempotent replay; preserve conflicting capture evidence and fail safely.
        if ($currentStatus === SubscriptionPayment::STATUS_VERIFIED) {
            $verifiedAttempt = $attempts->first(
                fn (SubscriptionPaymentAttempt $candidate): bool => strtoupper((string) $candidate->attempt_status) === SubscriptionPaymentAttempt::STATUS_VERIFIED
            );

            if ($event->status === GatewayWebhookEvent::STATUS_VERIFIED) {
                $existingRef = (string) ($lockedPayment->payment_reference ?? '');
                $isSameAttempt = $verifiedAttempt === null || (string) $verifiedAttempt->id === (string) $lockedAttempt->id;
                $isSameTransaction = $event->externalTransactionId === null
                    ? $isSameAttempt
                    : $existingRef === $event->externalTransactionId;

                if ($isSameAttempt && $isSameTransaction) {
                    return [
                        'processed' => false,
                        'idempotent_replay' => true,
                        'payment' => $lockedPayment->fresh(['attempts', 'events']),
                        'subscription' => $lockedPayment->subscription?->fresh(['featureSnapshots', 'limitSnapshots']),
                    ];
                }

                return $this->recordConflictingCaptureLocked(
                    lockedPayment: $lockedPayment,
                    lockedAttempt: $lockedAttempt,
                    verifiedAttempt: $verifiedAttempt,
                    provider: $event->provider,
                    externalOrderId: $event->externalOrderId,
                    externalTransactionId: $event->externalTransactionId,
                    amountPaise: $event->amountPaise,
                    currency: $event->currency,
                    actorId: $event->provider.'_WEBHOOK',
                    rawPayload: $event->rawPayload,
                    nowUtc: $nowUtc,
                );
            }

            // Late FAILED webhook from an older superseded attempt must never downgrade or trigger retries.
            if ($event->status === GatewayWebhookEvent::STATUS_FAILED
                && ($isSuperseded || ($verifiedAttempt !== null && (string) $verifiedAttempt->id !== (string) $lockedAttempt->id))) {
                $this->updateAttemptFailureMetadataLocked(
                    lockedAttempt: $lockedAttempt,
                    failureClassification: $event->failureClassification,
                    externalTransactionId: $event->externalTransactionId,
                    failureReason: $event->failureReason,
                    nowUtc: $nowUtc,
                );

                $this->ledger->recordPaymentEvent(
                    payment: $lockedPayment,
                    fromStatus: SubscriptionPayment::STATUS_VERIFIED,
                    toStatus: SubscriptionPayment::STATUS_VERIFIED,
                    actorType: SubscriptionAuditLog::ACTOR_GATEWAY,
                    actorId: $event->provider.'_WEBHOOK',
                    externalReference: $event->externalTransactionId ?? $event->externalOrderId,
                    reason: 'Ignored late failure webhook from superseded attempt after payment was already verified',
                    payload: $this->supersededAttemptEventPayload($attempts, $lockedAttempt, $event->failureClassification),
                    occurredAtUtc: $nowUtc,
                );

                return [
                    'processed' => false,
                    'idempotent_replay' => false,
                    'superseded_attempt' => true,
                    'payment' => $lockedPayment->fresh(['attempts', 'events']),
                    'subscription' => $lockedPayment->subscription?->fresh(['featureSnapshots', 'limitSnapshots']),
                ];
            }

            return $this->recordConflictingFailureAfterVerifiedLocked(
                lockedPayment: $lockedPayment,
                lockedAttempt: $lockedAttempt,
                event: $event,
                nowUtc: $nowUtc,
            );
        }

        if ($currentStatus === SubscriptionPayment::STATUS_FAILED && $event->status === GatewayWebhookEvent::STATUS_FAILED) {
            return [
                'processed' => false,
                'idempotent_replay' => true,
                'payment' => $lockedPayment->fresh(['attempts', 'events']),
                'subscription' => null,
            ];
        }

        if ($currentStatus !== SubscriptionPayment::STATUS_INITIATED) {
            if ($event->status === GatewayWebhookEvent::STATUS_VERIFIED) {
                return $this->recordLateCaptureOnTerminalPaymentLocked(
                    lockedPayment: $lockedPayment,
                    lockedAttempt: $lockedAttempt,
                    currentStatus: $currentStatus,
                    provider: $event->provider,
                    externalOrderId: $event->externalOrderId,
                    externalTransactionId: $event->externalTransactionId,
                    amountPaise: $event->amountPaise,
                    currency: $event->currency,
                    actorType: SubscriptionAuditLog::ACTOR_GATEWAY,
                    actorId: $event->provider.'_WEBHOOK',
                    rawPayload: $event->rawPayload,
                    errorCode: 'INVALID_PAYMENT_STATE_FOR_WEBHOOK',
                    message: "Webhook cannot update payment in status '{$currentStatus}'.",
                    reason: "Rejected capture webhook received while payment was in '{$currentStatus}' status; manual reconciliation required",
                    nowUtc: $nowUtc,
                );
            }

            throw new SubscriptionException(
                "Webhook cannot update payment in status '{$currentStatus}'.",
                'INVALID_PAYMENT_STATE_FOR_WEBHOOK',
                409
            );
        }

        if ($event->status === GatewayWebhookEvent::STATUS_VERIFIED) {
            $lockedPayment->gateway_provider = $event->provider;
            $lockedPayment->save();

            $lockedAttempt->attempt_status = SubscriptionPaymentAttempt::STATUS_VERIFIED;
            $lockedAttempt->external_transaction_id = $event->externalTransactionId ?? $lockedAttempt->external_order_id;
            $lockedAttempt->is_ambiguous = false;
            $lockedAttempt->reconciled_at = $nowUtc;
            $lockedAttempt->save();

            $verified = $this->purchases->verifyPaymentAndCreateEntitlementLocked(
                businessId: (string) $lockedPayment->business_id,
                paymentId: (string) $lockedPayment->id,
                actorType: SubscriptionAuditLog::ACTOR_GATEWAY,
                actorId: $event->provider.'_WEBHOOK',
                paymentReference: $event->externalTransactionId ?? ($event->externalOrderId ?? 'WEBHOOK_VERIFIED'),
                nowUtc: $nowUtc,
            );

            return [
                'processed' => true,
                'idempotent_replay' => false,
                'payment' => $verified['payment']->fresh(['attempts', 'events']),
                'subscription' => $verified['subscription'],
            ];
        }

        if ($event->status === GatewayWebhookEvent::STATUS_FAILED) {
            $this->updateAttemptFailureMetadataLocked(
                lockedAttempt: $lockedAttempt,
                failureClassification: $event->failureClassification,
                externalTransactionId: $event->externalTransactionId,
                failureReason: $event->failureReason,
                nowUtc: $nowUtc,
            );

            if ($isSuperseded) {
                $this->ledger->recordPaymentEvent(
                    payment: $lockedPayment,
                    fromStatus: SubscriptionPayment::STATUS_INITIATED,
                    toStatus: SubscriptionPayment::STATUS_INITIATED,
                    actorType: SubscriptionAuditLog::ACTOR_GATEWAY,
                    actorId: $event->provider.'_WEBHOOK',
                    externalReference: $event->externalTransactionId ?? $event->externalOrderId,
                    reason: 'Ignored failure webhook for superseded attempt while newer attempt remains viable',
                    payload: $this->supersededAttemptEventPayload($attempts, $lockedAttempt, $event->failureClassification),
                    occurredAtUtc: $nowUtc,
                );

                return [
                    'processed' => false,
                    'idempotent_replay' => false,
                    'superseded_attempt' => true,
                    'payment' => $lockedPayment->fresh(['attempts', 'events']),
                    'subscription' => null,
                ];
            }

            $failed = $this->purchases->recordPaymentFailureLocked(
                businessId: (string) $lockedPayment->business_id,
                paymentId: (string) $lockedPayment->id,
                failureReason: $event->failureReason ?? 'Gateway webhook confirmed payment failure',
                nowUtc: $nowUtc,
                actorType: SubscriptionAuditLog::ACTOR_GATEWAY,
                actorId: $event->provider.'_WEBHOOK',
                externalReference: $event->externalTransactionId ?? $event->externalOrderId,
            );

            return [
                'processed' => true,
                'idempotent_replay' => false,
                'payment' => $failed->fresh(['attempts', 'events']),
                'subscription' => null,
            ];
        }

        // Pending/intermediate webhook leaves payment INITIATED and logs an immutable payment event.
        $this->ledger->recordPaymentEvent(
            payment: $lockedPayment,
            fromStatus: SubscriptionPayment::STATUS_INITIATED,
            toStatus: SubscriptionPayment::STATUS_INITIATED,
            actorType: SubscriptionAuditLog::ACTOR_GATEWAY,
            actorId: $event->provider.'_WEBHOOK',
            externalReference: $event->externalTransactionId ?? $event->externalOrderId,
            reason: 'Gateway webhook reported pending status',
            payload: [
                'gateway_attempt_id' => (string) $lockedAttempt->id,
                'attempt_number' => (int) $lockedAttempt->attempt_number,
                'superseded_attempt' => $isSuperseded,
            ],
            occurredAtUtc: $nowUtc,
        );

        return [
            'processed' => true,
            'idempotent_replay' => false,
            'payment' => $lockedPayment->fresh(['attempts', 'events']),
            'subscription' => null,
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  array<string, string|array<int, string>|null>  $headers
     */
    private function parseAdapterWebhook(PaymentGatewayInterface $adapter, array $payload, array $headers): GatewayWebhookEvent
    {
        $method = new ReflectionMethod($adapter, 'parseWebhookPayload');
        if ($method->getNumberOfParameters() >= 2) {
            return $adapter->parseWebhookPayload($payload, $headers);
        }

        return $adapter->parseWebhookPayload($payload);
    }

    /**
     * @param  array<string, string|array<int, string>|null>  $headers
     * @return array<string, mixed>|null
     */
    private function decodeWebhookPayload(PaymentGatewayInterface $adapter, string $rawBody, array $headers): ?array
    {
        if (method_exists($adapter, 'decodeWebhookPayload')) {
            return $adapter->decodeWebhookPayload($rawBody, $headers);
        }

        $decoded = json_decode($rawBody, true);

        return is_array($decoded) ? $decoded : null;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function canonicalWebhookPayloadSha256(array $payload): string
    {
        $canonicalize = static function (mixed $value) use (&$canonicalize): mixed {
            if (! is_array($value)) {
                return $value;
            }
            if (array_is_list($value)) {
                return array_map($canonicalize, $value);
            }
            ksort($value);
            foreach ($value as $k => $v) {
                $value[$k] = $canonicalize($v);
            }

            return $value;
        };

        $encoded = json_encode(
            $canonicalize($payload),
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR
        );

        return hash('sha256', $encoded);
    }

    private function validateWebhookPaymentAndAmounts(
        SubscriptionPaymentAttempt $attempt,
        SubscriptionPayment $payment,
        GatewayWebhookEvent $event,
    ): void {
        if ($this->registry->adapterFor($event->provider) instanceof PaytmGatewayAdapter) {
            $configuredMid = trim((string) config('subscription.gateways.paytm.merchant_id', ''));
            $reportedMid = trim((string) ($event->merchantId ?? ''));
            if ($configuredMid === '' || $reportedMid === '' || ! hash_equals($configuredMid, $reportedMid)) {
                throw new SubscriptionException(
                    'Paytm webhook merchant ID (MID) is missing or does not match configured merchant.',
                    'WEBHOOK_MERCHANT_MISMATCH',
                    403
                );
            }
        }

        if ($event->paymentId !== null && $event->paymentId !== '' && (string) $attempt->subscription_payment_id !== $event->paymentId) {
            throw new SubscriptionException(
                'Webhook payment ownership mismatch.',
                'WEBHOOK_OWNERSHIP_MISMATCH',
                403
            );
        }

        if ($event->status === GatewayWebhookEvent::STATUS_VERIFIED) {
            if ($this->registry->adapterFor($event->provider) instanceof PaytmGatewayAdapter
                && ($event->externalTransactionId === null || trim($event->externalTransactionId) === '')) {
                throw new SubscriptionException(
                    'Paytm verified webhook must include transaction ID (TXNID).',
                    'WEBHOOK_TRANSACTION_ID_REQUIRED',
                    422
                );
            }

            if ($event->amountPaise === null || (int) $event->amountPaise !== (int) $payment->amount_paise) {
                throw new SubscriptionException(
                    'Webhook transaction amount is missing or does not match expected payment amount.',
                    'WEBHOOK_AMOUNT_MISMATCH',
                    422
                );
            }

            $expectedCurrency = strtoupper(trim((string) $payment->currency));
            $reportedCurrency = strtoupper(trim((string) ($event->currency ?? '')));
            if ($reportedCurrency === '' || $reportedCurrency !== $expectedCurrency) {
                throw new SubscriptionException(
                    'Webhook transaction currency is missing or does not match expected payment currency.',
                    'WEBHOOK_CURRENCY_MISMATCH',
                    422
                );
            }

            return;
        }

        if ($event->amountPaise !== null && (int) $event->amountPaise !== (int) $payment->amount_paise) {
            throw new SubscriptionException(
                'Webhook transaction amount mismatch.',
                'WEBHOOK_AMOUNT_MISMATCH',
                422
            );
        }

        $reportedCurrency = strtoupper(trim((string) ($event->currency ?? '')));
        if ($reportedCurrency !== '' && $reportedCurrency !== strtoupper(trim((string) $payment->currency))) {
            throw new SubscriptionException(
                'Webhook transaction currency mismatch.',
                'WEBHOOK_CURRENCY_MISMATCH',
                422
            );
        }
    }

    private function tryClaimWebhookEvent(
        string $provider,
        string $gatewayEventId,
        string $eventIdSource,
        string $eventType,
        string $externalOrderId,
        ?string $externalTransactionId,
        SubscriptionPayment $payment,
        string $payloadSha256,
        CarbonImmutable $nowUtc,
    ): ?int {
        try {
            $record = GatewayWebhookEventRecord::create([
                'gateway_provider' => $provider,
                'gateway_event_id' => $gatewayEventId,
                'event_id_source' => $eventIdSource,
                'event_type' => $eventType,
                'external_order_id' => $externalOrderId,
                'external_transaction_id' => $externalTransactionId,
                'subscription_payment_id' => (string) $payment->id,
                'business_id' => (string) $payment->business_id,
                'payload_sha256' => $payloadSha256,
                'processing_status' => GatewayWebhookEventRecord::STATUS_PROCESSING,
                'delivery_count' => 1,
                'first_seen_at' => $nowUtc,
                'last_seen_at' => $nowUtc,
            ]);

            return (int) $record->id;
        } catch (QueryException $e) {
            if ($this->isUniqueConstraintViolation($e)) {
                return null;
            }

            throw $e;
        }
    }

    private function isUniqueConstraintViolation(QueryException $exception): bool
    {
        $sqlState = (string) ($exception->errorInfo[0] ?? $exception->getCode());
        $driverCode = (int) ($exception->errorInfo[1] ?? 0);

        return in_array($sqlState, ['23000', '23505'], true)
            || in_array($driverCode, [1062, 19, 2067], true);
    }

    private function markWebhookEventFailed(
        string $provider,
        string $gatewayEventId,
        ?int $claimedEventId,
        Throwable $exception,
    ): void {
        $query = $claimedEventId !== null
            ? GatewayWebhookEventRecord::query()->where('id', $claimedEventId)
            : GatewayWebhookEventRecord::query()
                ->where('gateway_provider', $provider)
                ->where('gateway_event_id', $gatewayEventId);

        $existing = $query->first();
        if (! $existing || in_array((string) $existing->processing_status, [
            GatewayWebhookEventRecord::STATUS_COMPLETED,
            GatewayWebhookEventRecord::STATUS_CONFLICT,
        ], true)) {
            return;
        }

        $existing->processing_status = GatewayWebhookEventRecord::STATUS_FAILED;
        $existing->http_status = $exception instanceof SubscriptionException ? $exception->statusCode : 500;
        $existing->response_code = $exception instanceof SubscriptionException ? $exception->errorCode : 'WEBHOOK_PROCESSING_FAILED';
        $existing->response_summary = substr($exception->getMessage(), 0, 255);
        $existing->last_seen_at = CarbonImmutable::now('UTC');
        $existing->save();
    }

    /**
     * @return array<string, mixed>
     */
    private function recordWebhookPayloadConflictLocked(
        GatewayWebhookEventRecord $lockedEvent,
        SubscriptionPayment $lockedPayment,
        GatewayWebhookEvent $event,
        string $incomingPayloadSha256,
        CarbonImmutable $nowUtc,
    ): array {
        $conflicts = is_array($lockedEvent->conflict_payload) ? $lockedEvent->conflict_payload : [];
        $conflicts[] = [
            'incoming_event_type' => $event->eventType ?? $event->status,
            'incoming_status' => $event->status,
            'incoming_payload_sha256' => $incomingPayloadSha256,
            'incoming_external_order_id' => $event->externalOrderId,
            'incoming_external_transaction_id' => $event->externalTransactionId,
            'incoming_amount_paise' => $event->amountPaise,
            'incoming_currency' => $event->currency,
            'detected_at' => $nowUtc->toIso8601String(),
        ];
        $lockedEvent->delivery_count = ((int) $lockedEvent->delivery_count) + 1;
        $lockedEvent->last_seen_at = $nowUtc;
        $lockedEvent->conflict_payload = $conflicts;
        $lockedEvent->save();

        $this->ledger->recordAudit(
            businessId: (string) $lockedPayment->business_id,
            eventType: 'WEBHOOK_EVENT_PAYLOAD_CONFLICT',
            actorType: SubscriptionAuditLog::ACTOR_GATEWAY,
            actorId: $event->provider.'_WEBHOOK',
            businessSubscriptionId: $lockedPayment->business_subscription_id ? (string) $lockedPayment->business_subscription_id : null,
            paymentId: (string) $lockedPayment->id,
            reason: 'Webhook event ID reused with mismatched canonical payload hash; conflicting payload rejected',
            previousState: [
                'gateway_provider' => (string) $lockedEvent->gateway_provider,
                'gateway_event_id' => (string) $lockedEvent->gateway_event_id,
                'payload_sha256' => (string) $lockedEvent->payload_sha256,
                'processing_status' => (string) $lockedEvent->processing_status,
            ],
            newState: [
                'incoming_payload_sha256' => $incomingPayloadSha256,
                'incoming_status' => $event->status,
                'incoming_external_transaction_id' => $event->externalTransactionId,
                'incoming_amount_paise' => $event->amountPaise,
            ],
            occurredAtUtc: $nowUtc,
        );

        return [
            '__conflict_exception' => [
                'message' => 'Webhook event ID already exists with a different payload hash.',
                'code' => 'WEBHOOK_EVENT_PAYLOAD_CONFLICT',
                'status' => 409,
                'details' => [
                    'gateway_provider' => (string) $lockedEvent->gateway_provider,
                    'gateway_event_id' => (string) $lockedEvent->gateway_event_id,
                    'expected_payload_sha256' => (string) $lockedEvent->payload_sha256,
                    'incoming_payload_sha256' => $incomingPayloadSha256,
                ],
            ],
        ];
    }

    /**
     * @param  list<string>  $enabledProviders
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    private function reconcileAttemptOutcome(
        SubscriptionPayment $payment,
        SubscriptionPaymentAttempt $attempt,
        array $enabledProviders,
        string $actorId,
        array $context,
        ?CarbonImmutable $atUtc = null,
    ): array {
        $adapter = $this->registry->adapterFor($attempt->gateway_provider);
        $statusResult = $adapter->fetchTransactionStatus($payment, $attempt);

        if ($statusResult->outcome === GatewayStatusResult::OUTCOME_PAID) {
            return $this->applyStatusResult(
                $payment,
                $attempt,
                $statusResult,
                SubscriptionAuditLog::ACTOR_GATEWAY,
                $attempt->gateway_provider.'_RECONCILE',
                $atUtc
            );
        }

        if ($statusResult->outcome === GatewayStatusResult::OUTCOME_PENDING_UNKNOWN) {
            $this->ledger->withBusinessLock((string) $payment->business_id, function ($business, CarbonImmutable $nowUtc) use ($payment, $attempt, $statusResult): void {
                $lockedAttempt = SubscriptionPaymentAttempt::query()->where('id', (string) $attempt->id)->lockForUpdate()->firstOrFail();
                $lockedAttempt->attempt_status = SubscriptionPaymentAttempt::STATUS_RECONCILING;
                $lockedAttempt->is_ambiguous = true;
                $lockedAttempt->error_code = $statusResult->errorCode ?? $lockedAttempt->error_code;
                $lockedAttempt->error_message = $statusResult->errorMessage ?? $lockedAttempt->error_message;
                $lockedAttempt->save();

                $this->ledger->recordPaymentEvent(
                    payment: $payment,
                    fromStatus: SubscriptionPayment::STATUS_INITIATED,
                    toStatus: SubscriptionPayment::STATUS_INITIATED,
                    actorType: SubscriptionAuditLog::ACTOR_GATEWAY,
                    actorId: $lockedAttempt->gateway_provider.'_RECONCILE',
                    externalReference: $lockedAttempt->external_order_id,
                    reason: 'Ambiguous primary gateway outcome still pending; fallback suppressed to prevent duplicate charge',
                    payload: ['attempt_id' => (string) $lockedAttempt->id, 'error_code' => $statusResult->errorCode],
                    occurredAtUtc: $nowUtc,
                );
            }, $atUtc);

            throw new SubscriptionException(
                'Primary payment gateway transaction status is currently unconfirmed. Please check status again before starting another payment attempt.',
                'GATEWAY_RECONCILIATION_PENDING',
                409,
                [
                    'payment_id' => (string) $payment->id,
                    'gateway' => $attempt->gateway_provider,
                    'reconciliation_required' => true,
                    'fallback_attempted' => false,
                ]
            );
        }

        if ($statusResult->outcome === GatewayStatusResult::OUTCOME_CUSTOMER_DECLINED) {
            $this->applyStatusResult(
                $payment,
                $attempt,
                $statusResult,
                SubscriptionAuditLog::ACTOR_GATEWAY,
                $attempt->gateway_provider.'_RECONCILE',
                $atUtc
            );

            throw new SubscriptionException(
                $statusResult->errorMessage ?? 'Payment declined after reconciliation.',
                'PAYMENT_CUSTOMER_DECLINED',
                402,
                ['payment_id' => (string) $payment->id, 'gateway' => $attempt->gateway_provider, 'fallback_attempted' => false]
            );
        }

        // Confirmed FAILED / NOT_PAID after reconciliation -> safe to try fallback if enabled!
        $reconcileOutcomeState = $this->ledger->withBusinessLock((string) $payment->business_id, function ($business, CarbonImmutable $nowUtc) use ($payment, $attempt, $statusResult): array {
            $lockedPayment = SubscriptionPayment::query()->where('id', (string) $payment->id)->lockForUpdate()->firstOrFail();
            $attempts = $this->loadLockedPaymentAttempts((string) $lockedPayment->id);
            $lockedAttempt = $attempts->firstWhere('id', (string) $attempt->id) ?? $attempt;

            $paymentStatus = strtoupper((string) $lockedPayment->status);
            if ($paymentStatus === SubscriptionPayment::STATUS_VERIFIED) {
                return [
                    'action' => 'return',
                    'result' => [
                        'payment' => $lockedPayment->fresh(['attempts', 'events']),
                        'subscription' => $lockedPayment->subscription?->fresh(['featureSnapshots', 'limitSnapshots']),
                        'checkout' => null,
                        'fallback_used' => $attempts->count() > 1,
                        'idempotent_replay' => true,
                    ],
                ];
            }

            if ($paymentStatus !== SubscriptionPayment::STATUS_INITIATED) {
                throw new SubscriptionException(
                    "Payment '{$lockedPayment->id}' is already in terminal status '{$lockedPayment->status}'.",
                    'PAYMENT_TERMINAL_FOR_IDEMPOTENCY_KEY',
                    409,
                    ['payment_id' => (string) $lockedPayment->id, 'payment_status' => $lockedPayment->status]
                );
            }

            if ($lockedAttempt->attempt_status !== SubscriptionPaymentAttempt::STATUS_VERIFIED) {
                $lockedAttempt->attempt_status = SubscriptionPaymentAttempt::STATUS_TECHNICAL_FAILURE;
                $lockedAttempt->failure_classification = $statusResult->failureClassification ?? SubscriptionPaymentAttempt::FAILURE_GATEWAY_TECHNICAL_ERROR;
                $lockedAttempt->error_code = $statusResult->errorCode;
                $lockedAttempt->error_message = $statusResult->errorMessage;
                $lockedAttempt->is_ambiguous = false;
                $lockedAttempt->reconciled_at = $nowUtc;
                $lockedAttempt->save();

                $this->ledger->recordPaymentEvent(
                    payment: $lockedPayment,
                    fromStatus: SubscriptionPayment::STATUS_INITIATED,
                    toStatus: SubscriptionPayment::STATUS_INITIATED,
                    actorType: SubscriptionAuditLog::ACTOR_GATEWAY,
                    actorId: $lockedAttempt->gateway_provider.'_RECONCILE',
                    externalReference: $lockedAttempt->external_order_id,
                    reason: 'Reconciled timed-out primary attempt as failed (not charged); eligible for fallback',
                    payload: ['attempt_id' => (string) $lockedAttempt->id],
                    occurredAtUtc: $nowUtc,
                );
            }

            $existingFallback = $attempts->first(
                fn (SubscriptionPaymentAttempt $candidate): bool => (string) $candidate->id !== (string) $lockedAttempt->id
                    && ((int) $candidate->attempt_number > (int) $lockedAttempt->attempt_number
                        || (string) ($candidate->fallback_from_attempt_id ?? '') === (string) $lockedAttempt->id)
            );
            if ($existingFallback) {
                return [
                    'action' => 'existing_fallback',
                    'payment' => $lockedPayment,
                    'attempt' => $lockedAttempt,
                    'fallback_provider' => (string) $existingFallback->gateway_provider,
                ];
            }

            $attemptedProviders = $attempts
                ->pluck('gateway_provider')
                ->map(static fn ($provider): string => strtoupper(trim((string) $provider)))
                ->push(strtoupper(trim((string) $lockedAttempt->gateway_provider)))
                ->unique()
                ->values()
                ->all();

            return [
                'action' => 'proceed',
                'payment' => $lockedPayment,
                'attempt' => $lockedAttempt,
                'attempted_providers' => $attemptedProviders,
            ];
        }, $atUtc);

        if ($reconcileOutcomeState['action'] === 'return') {
            return $reconcileOutcomeState['result'];
        }

        if ($reconcileOutcomeState['action'] === 'existing_fallback') {
            return $this->attemptFallbackGateway(
                payment: $reconcileOutcomeState['payment'],
                failedAttempt: $reconcileOutcomeState['attempt'],
                fallbackProvider: $reconcileOutcomeState['fallback_provider'],
                actorId: $actorId,
                context: $context,
                primaryFailureReason: $statusResult->errorMessage ?? 'Primary gateway failed after reconciliation',
                atUtc: $atUtc,
            );
        }

        /** @var array<int, string> $attemptedProviders */
        $attemptedProviders = $reconcileOutcomeState['attempted_providers'];
        $fallbackProvider = $this->findNextFallbackProvider($enabledProviders, $attemptedProviders);
        if ($fallbackProvider !== null) {
            return $this->attemptFallbackGateway(
                payment: $reconcileOutcomeState['payment'],
                failedAttempt: $reconcileOutcomeState['attempt'],
                fallbackProvider: $fallbackProvider,
                actorId: $actorId,
                context: $context,
                primaryFailureReason: $statusResult->errorMessage ?? 'Primary gateway failed after reconciliation',
                atUtc: $atUtc,
            );
        }

        $this->purchases->recordPaymentFailure(
            businessId: (string) $payment->business_id,
            paymentId: (string) $payment->id,
            failureReason: $statusResult->errorMessage ?? 'Primary gateway failed and no fallback gateway is available',
            actorType: SubscriptionAuditLog::ACTOR_GATEWAY,
            actorId: $attempt->gateway_provider.'_RECONCILE',
            externalReference: $attempt->external_order_id,
            atUtc: $atUtc,
        );

        throw new SubscriptionException(
            $statusResult->errorMessage ?? 'Payment failed and no fallback gateway is available.',
            'GATEWAY_RECONCILED_FAILED',
            502,
            ['payment_id' => (string) $payment->id]
        );
    }

    /**
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    private function attemptFallbackGateway(
        SubscriptionPayment $payment,
        SubscriptionPaymentAttempt $failedAttempt,
        string $fallbackProvider,
        string $actorId,
        array $context,
        string $primaryFailureReason,
        ?CarbonImmutable $atUtc = null,
    ): array {
        $reservation = $this->ledger->withBusinessLock((string) $payment->business_id, function ($business, CarbonImmutable $nowUtc) use (
            $payment,
            $failedAttempt,
            $fallbackProvider,
        ): array {
            $lockedPayment = SubscriptionPayment::query()->where('id', (string) $payment->id)->lockForUpdate()->firstOrFail();
            $attempts = $this->loadLockedPaymentAttempts((string) $lockedPayment->id);
            $lockedFailedAttempt = $attempts->firstWhere('id', (string) $failedAttempt->id) ?? $failedAttempt;

            $status = strtoupper((string) $lockedPayment->status);
            if ($status === SubscriptionPayment::STATUS_VERIFIED) {
                return [
                    'action' => 'return',
                    'result' => [
                        'payment' => $lockedPayment->fresh(['attempts', 'events']),
                        'subscription' => $lockedPayment->subscription?->fresh(['featureSnapshots', 'limitSnapshots']),
                        'checkout' => null,
                        'fallback_used' => $attempts->count() > 1,
                        'idempotent_replay' => true,
                    ],
                ];
            }

            if ($status !== SubscriptionPayment::STATUS_INITIATED) {
                throw new SubscriptionException(
                    "Payment '{$lockedPayment->id}' is already in terminal status '{$lockedPayment->status}'.",
                    'PAYMENT_TERMINAL_FOR_IDEMPOTENCY_KEY',
                    409,
                    ['payment_id' => (string) $lockedPayment->id, 'payment_status' => $lockedPayment->status]
                );
            }

            // If another concurrent worker already reserved or completed a fallback attempt, never issue a second fallback order.
            $existingFallback = $attempts->first(
                fn (SubscriptionPaymentAttempt $candidate): bool => (string) $candidate->id !== (string) $lockedFailedAttempt->id
                    && ((int) $candidate->attempt_number > (int) $lockedFailedAttempt->attempt_number
                        || (string) ($candidate->fallback_from_attempt_id ?? '') === (string) $lockedFailedAttempt->id)
            );
            if ($existingFallback) {
                if ($existingFallback->attempt_status === SubscriptionPaymentAttempt::STATUS_INITIATED) {
                    if ($existingFallback->external_order_id !== null) {
                        return [
                            'action' => 'return',
                            'result' => $this->buildCheckoutReplayResult(
                                payment: $lockedPayment,
                                attempt: $existingFallback,
                                fallbackUsed: true,
                            ),
                        ];
                    }

                    throw new SubscriptionException(
                        'A fallback checkout attempt is already in progress for this payment. Please wait briefly and retry.',
                        'CHECKOUT_IN_PROGRESS',
                        409,
                        ['payment_id' => (string) $lockedPayment->id, 'attempt_id' => (string) $existingFallback->id]
                    );
                }

                throw new SubscriptionException(
                    'Fallback gateway transaction status requires reconciliation before retrying.',
                    'GATEWAY_RECONCILIATION_PENDING',
                    409,
                    ['payment_id' => (string) $lockedPayment->id, 'gateway' => $existingFallback->gateway_provider, 'reconciliation_required' => true]
                );
            }

            $fallbackAttempt = $this->createAttemptLocked($lockedPayment, $fallbackProvider, $nowUtc, $lockedFailedAttempt);

            return [
                'action' => 'create_order',
                'payment' => $lockedPayment,
                'attempt' => $fallbackAttempt,
            ];
        }, $atUtc);

        if ($reservation['action'] === 'return') {
            return $reservation['result'];
        }

        /** @var SubscriptionPayment $lockedPayment */
        $lockedPayment = $reservation['payment'];
        /** @var SubscriptionPaymentAttempt $fallbackAttempt */
        $fallbackAttempt = $reservation['attempt'];

        $fallbackAdapter = $this->registry->adapterFor($fallbackProvider);
        $orderResult = $fallbackAdapter->createOrder($lockedPayment, $fallbackAttempt->gateway_idempotency_key, array_merge($context, [
            'attempt_number' => $fallbackAttempt->attempt_number,
        ]));

        $fallbackAttempt = $this->recordAttemptOrderResult($lockedPayment, $fallbackAttempt, $orderResult, $atUtc);

        if ($orderResult->succeeded) {
            return [
                'payment' => $lockedPayment->fresh(['attempts', 'events']),
                'subscription' => $lockedPayment->subscription?->fresh(['featureSnapshots', 'limitSnapshots']),
                'checkout' => $orderResult->checkoutPayload,
                'fallback_used' => true,
                'primary_failure_reason' => $primaryFailureReason,
                'idempotent_replay' => false,
            ];
        }

        if ($orderResult->isAmbiguous || $orderResult->failureClassification === SubscriptionPaymentAttempt::FAILURE_GATEWAY_TIMEOUT) {
            throw new SubscriptionException(
                'Fallback gateway timed out; reconciliation is required before retrying.',
                'GATEWAY_RECONCILIATION_PENDING',
                409,
                ['payment_id' => (string) $payment->id, 'gateway' => $fallbackProvider, 'reconciliation_required' => true]
            );
        }

        $this->purchases->recordPaymentFailure(
            businessId: (string) $payment->business_id,
            paymentId: (string) $payment->id,
            failureReason: $orderResult->errorMessage ?? 'Both primary and fallback gateways failed',
            actorType: SubscriptionAuditLog::ACTOR_GATEWAY,
            actorId: $fallbackProvider,
            externalReference: $orderResult->externalOrderId,
            atUtc: $atUtc,
        );

        throw new SubscriptionException(
            $orderResult->errorMessage ?? 'Unable to initiate payment with fallback gateway.',
            $orderResult->errorCode ?? 'FALLBACK_GATEWAY_FAILED',
            502,
            ['payment_id' => (string) $payment->id, 'gateway' => $fallbackProvider, 'fallback_attempted' => true]
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function applyStatusResult(
        SubscriptionPayment $payment,
        SubscriptionPaymentAttempt $attempt,
        GatewayStatusResult $statusResult,
        string $actorType,
        string $actorId,
        ?CarbonImmutable $atUtc = null,
    ): array {
        if ($statusResult->outcome === GatewayStatusResult::OUTCOME_PAID) {
            $expectedOrderId = trim((string) ($attempt->external_order_id ?? ''));
            $reportedOrderId = trim((string) ($statusResult->externalOrderId ?? ''));
            if ($expectedOrderId === '' || $reportedOrderId === '' || $reportedOrderId !== $expectedOrderId) {
                throw new SubscriptionException(
                    'Reconciled gateway order ID is missing or does not match expected attempt order ID.',
                    'RECONCILIATION_ORDER_MISMATCH',
                    422
                );
            }

            if ($statusResult->amountPaise === null || (int) $statusResult->amountPaise !== (int) $payment->amount_paise) {
                throw new SubscriptionException(
                    'Reconciled gateway amount is missing or does not match expected payment amount.',
                    'RECONCILIATION_AMOUNT_MISMATCH',
                    422
                );
            }

            $expectedCurrency = strtoupper(trim((string) $payment->currency));
            $reportedCurrency = strtoupper(trim((string) ($statusResult->currency ?? '')));
            if ($reportedCurrency === '' || $reportedCurrency !== $expectedCurrency) {
                throw new SubscriptionException(
                    'Reconciled gateway currency is missing or does not match expected payment currency.',
                    'RECONCILIATION_CURRENCY_MISMATCH',
                    422
                );
            }

            $txResult = $this->ledger->withBusinessLock((string) $payment->business_id, function ($business, CarbonImmutable $nowUtc) use (
                $payment,
                $attempt,
                $statusResult,
                $actorType,
                $actorId,
            ): array {
                $lockedPayment = SubscriptionPayment::query()->where('id', (string) $payment->id)->lockForUpdate()->firstOrFail();
                $attempts = $this->loadLockedPaymentAttempts((string) $lockedPayment->id);
                $lockedAttempt = $attempts->firstWhere('id', (string) $attempt->id)
                    ?? SubscriptionPaymentAttempt::query()->where('id', (string) $attempt->id)->lockForUpdate()->firstOrFail();

                $lockedExpectedOrderId = trim((string) ($lockedAttempt->external_order_id ?? ''));
                $lockedReportedOrderId = trim((string) ($statusResult->externalOrderId ?? ''));
                if ($lockedExpectedOrderId === '' || $lockedReportedOrderId === '' || $lockedReportedOrderId !== $lockedExpectedOrderId) {
                    throw new SubscriptionException(
                        'Reconciled gateway order ID is missing or does not match expected attempt order ID.',
                        'RECONCILIATION_ORDER_MISMATCH',
                        422
                    );
                }

                $currentStatus = strtoupper((string) $lockedPayment->status);
                if ($currentStatus === SubscriptionPayment::STATUS_VERIFIED) {
                    $verifiedAttempt = $attempts->first(
                        fn (SubscriptionPaymentAttempt $candidate): bool => strtoupper((string) $candidate->attempt_status) === SubscriptionPaymentAttempt::STATUS_VERIFIED
                    );
                    $existingRef = (string) ($lockedPayment->payment_reference ?? '');
                    $isSameAttempt = $verifiedAttempt === null || (string) $verifiedAttempt->id === (string) $lockedAttempt->id;
                    $isSameTransaction = $statusResult->externalTransactionId === null
                        ? $isSameAttempt
                        : $existingRef === $statusResult->externalTransactionId;

                    if ($isSameAttempt && $isSameTransaction) {
                        return [
                            'payment' => $lockedPayment->fresh(['attempts', 'events']),
                            'subscription' => $lockedPayment->subscription?->fresh(['featureSnapshots', 'limitSnapshots']),
                            'reconciled' => false,
                            'status' => SubscriptionPayment::STATUS_VERIFIED,
                        ];
                    }

                    return $this->recordConflictingCaptureLocked(
                        lockedPayment: $lockedPayment,
                        lockedAttempt: $lockedAttempt,
                        verifiedAttempt: $verifiedAttempt,
                        provider: $lockedAttempt->gateway_provider,
                        externalOrderId: $statusResult->externalOrderId ?? $lockedAttempt->external_order_id,
                        externalTransactionId: $statusResult->externalTransactionId,
                        amountPaise: $statusResult->amountPaise,
                        currency: $statusResult->currency,
                        actorId: $actorId,
                        rawPayload: $statusResult->rawResponse,
                        nowUtc: $nowUtc,
                        actorType: $actorType,
                    );
                }

                if ($currentStatus !== SubscriptionPayment::STATUS_INITIATED) {
                    return $this->recordLateCaptureOnTerminalPaymentLocked(
                        lockedPayment: $lockedPayment,
                        lockedAttempt: $lockedAttempt,
                        currentStatus: $currentStatus,
                        provider: $lockedAttempt->gateway_provider,
                        externalOrderId: $statusResult->externalOrderId ?? $lockedAttempt->external_order_id,
                        externalTransactionId: $statusResult->externalTransactionId,
                        amountPaise: $statusResult->amountPaise,
                        currency: $statusResult->currency,
                        actorType: $actorType,
                        actorId: $actorId,
                        rawPayload: $statusResult->rawResponse,
                        errorCode: 'RECONCILIATION_CONFLICT_TERMINAL_STATE',
                        message: "Reconciliation cannot verify payment in status '{$currentStatus}'; late capture evidence preserved for manual review.",
                        reason: "Reconciliation detected successful capture while payment was in '{$currentStatus}' status; manual reconciliation required",
                        nowUtc: $nowUtc,
                    );
                }

                $lockedPayment->gateway_provider = $lockedAttempt->gateway_provider;
                $lockedPayment->save();

                $lockedAttempt->attempt_status = SubscriptionPaymentAttempt::STATUS_VERIFIED;
                $lockedAttempt->external_transaction_id = $statusResult->externalTransactionId ?? $lockedAttempt->external_order_id;
                $lockedAttempt->is_ambiguous = false;
                $lockedAttempt->reconciled_at = $nowUtc;
                $lockedAttempt->save();

                $verified = $this->purchases->verifyPaymentAndCreateEntitlementLocked(
                    businessId: (string) $lockedPayment->business_id,
                    paymentId: (string) $lockedPayment->id,
                    actorType: $actorType,
                    actorId: $actorId,
                    paymentReference: $statusResult->externalTransactionId ?? ($lockedAttempt->external_order_id ?? 'RECONCILED_PAID'),
                    nowUtc: $nowUtc,
                );

                return [
                    'payment' => $verified['payment']->fresh(['attempts', 'events']),
                    'subscription' => $verified['subscription'],
                    'reconciled' => true,
                    'status' => SubscriptionPayment::STATUS_VERIFIED,
                ];
            }, $atUtc);

            $this->throwIfConflictException($txResult);

            return $txResult;
        }

        if (in_array($statusResult->outcome, [GatewayStatusResult::OUTCOME_FAILED, GatewayStatusResult::OUTCOME_CUSTOMER_DECLINED], true)) {
            $failed = $this->ledger->withBusinessLock((string) $payment->business_id, function ($business, CarbonImmutable $nowUtc) use (
                $payment,
                $attempt,
                $statusResult,
                $actorType,
                $actorId,
            ): SubscriptionPayment {
                $lockedPayment = SubscriptionPayment::query()->where('id', (string) $payment->id)->lockForUpdate()->firstOrFail();
                $attempts = $this->loadLockedPaymentAttempts((string) $lockedPayment->id);
                $lockedAttempt = $attempts->firstWhere('id', (string) $attempt->id)
                    ?? SubscriptionPaymentAttempt::query()->where('id', (string) $attempt->id)->lockForUpdate()->firstOrFail();

                $classification = $statusResult->outcome === GatewayStatusResult::OUTCOME_CUSTOMER_DECLINED
                    ? SubscriptionPaymentAttempt::FAILURE_CUSTOMER_DECLINED
                    : ($statusResult->failureClassification ?? SubscriptionPaymentAttempt::FAILURE_GATEWAY_TECHNICAL_ERROR);
                $this->updateAttemptFailureMetadataLocked(
                    lockedAttempt: $lockedAttempt,
                    failureClassification: $classification,
                    externalTransactionId: $statusResult->externalTransactionId,
                    failureReason: $statusResult->errorMessage,
                    nowUtc: $nowUtc,
                    errorCode: $statusResult->errorCode,
                );

                $currentStatus = strtoupper((string) $lockedPayment->status);
                if ($currentStatus === SubscriptionPayment::STATUS_VERIFIED) {
                    $this->ledger->recordPaymentEvent(
                        payment: $lockedPayment,
                        fromStatus: SubscriptionPayment::STATUS_VERIFIED,
                        toStatus: SubscriptionPayment::STATUS_VERIFIED,
                        actorType: $actorType,
                        actorId: $actorId,
                        externalReference: $statusResult->externalTransactionId ?? $lockedAttempt->external_order_id,
                        reason: 'Ignored late failure reconciliation after payment was already verified',
                        payload: $this->supersededAttemptEventPayload($attempts, $lockedAttempt, $classification),
                        occurredAtUtc: $nowUtc,
                    );

                    return $lockedPayment;
                }

                if ($currentStatus === SubscriptionPayment::STATUS_INITIATED
                    && $this->isAttemptSuperseded($attempts, $lockedAttempt)) {
                    $this->ledger->recordPaymentEvent(
                        payment: $lockedPayment,
                        fromStatus: SubscriptionPayment::STATUS_INITIATED,
                        toStatus: SubscriptionPayment::STATUS_INITIATED,
                        actorType: $actorType,
                        actorId: $actorId,
                        externalReference: $statusResult->externalTransactionId ?? $lockedAttempt->external_order_id,
                        reason: 'Ignored failure reconciliation for superseded attempt while newer attempt remains viable',
                        payload: $this->supersededAttemptEventPayload($attempts, $lockedAttempt, $classification),
                        occurredAtUtc: $nowUtc,
                    );

                    return $lockedPayment;
                }

                return $this->purchases->recordPaymentFailureLocked(
                    businessId: (string) $lockedPayment->business_id,
                    paymentId: (string) $lockedPayment->id,
                    failureReason: $statusResult->errorMessage ?? 'Reconciliation confirmed payment failure',
                    nowUtc: $nowUtc,
                    actorType: $actorType,
                    actorId: $actorId,
                    externalReference: $statusResult->externalTransactionId ?? $attempt->external_order_id,
                );
            }, $atUtc);

            $freshPayment = $failed->fresh(['attempts', 'events']);
            $isVerified = strtoupper((string) ($freshPayment->status ?? '')) === SubscriptionPayment::STATUS_VERIFIED;

            return [
                'payment' => $freshPayment,
                'subscription' => $isVerified
                    ? $freshPayment->subscription?->fresh(['featureSnapshots', 'limitSnapshots'])
                    : null,
                'reconciled' => ! $isVerified && strtoupper((string) $freshPayment->status) === SubscriptionPayment::STATUS_FAILED,
                'status' => $freshPayment->status,
            ];
        }

        return [
            'payment' => $payment->fresh(['attempts', 'events']),
            'subscription' => null,
            'reconciled' => false,
            'status' => $payment->status,
            'message' => $statusResult->errorMessage ?? 'Transaction outcome remains pending with gateway.',
        ];
    }

    private function createAttemptLocked(
        SubscriptionPayment $lockedPayment,
        string $provider,
        CarbonImmutable $nowUtc,
        ?SubscriptionPaymentAttempt $fallbackFrom = null,
    ): SubscriptionPaymentAttempt {
        $nextNumber = ((int) (SubscriptionPaymentAttempt::query()
            ->where('subscription_payment_id', (string) $lockedPayment->id)
            ->max('attempt_number') ?? 0)) + 1;

        $attemptKey = "{$lockedPayment->id}:attempt:{$nextNumber}:{$provider}";

        if ($fallbackFrom !== null) {
            $lockedPayment->gateway_provider = $provider;
            $lockedPayment->save();

            $this->ledger->recordPaymentEvent(
                payment: $lockedPayment,
                fromStatus: $lockedPayment->status,
                toStatus: $lockedPayment->status,
                actorType: SubscriptionAuditLog::ACTOR_SYSTEM,
                actorId: 'GATEWAY_ORCHESTRATOR',
                externalReference: $fallbackFrom->external_order_id,
                reason: "Automatic fallback from {$fallbackFrom->gateway_provider} to {$provider}",
                payload: [
                    'fallback_from_attempt_id' => (string) $fallbackFrom->id,
                    'fallback_to_provider' => $provider,
                    'attempt_number' => $nextNumber,
                ],
                occurredAtUtc: $nowUtc,
            );
        }

        return SubscriptionPaymentAttempt::create([
            'id' => (string) Str::uuid(),
            'subscription_payment_id' => (string) $lockedPayment->id,
            'business_id' => (string) $lockedPayment->business_id,
            'attempt_number' => $nextNumber,
            'gateway_provider' => $provider,
            'attempt_status' => SubscriptionPaymentAttempt::STATUS_INITIATED,
            'gateway_idempotency_key' => $attemptKey,
            'fallback_from_attempt_id' => $fallbackFrom ? (string) $fallbackFrom->id : null,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function buildCheckoutReplayResult(
        SubscriptionPayment $payment,
        SubscriptionPaymentAttempt $attempt,
        bool $fallbackUsed,
    ): array {
        $existingPayload = $attempt->gateway_response_payload['checkout_payload'] ?? null;

        return [
            'payment' => $payment->fresh(['attempts', 'events']),
            'subscription' => $payment->subscription?->fresh(['featureSnapshots', 'limitSnapshots']),
            'checkout' => is_array($existingPayload) ? $existingPayload : [
                'gateway' => $attempt->gateway_provider,
                'order_id' => $attempt->external_order_id,
                'amount_paise' => (int) $payment->amount_paise,
                'currency' => (string) $payment->currency,
            ],
            'fallback_used' => $fallbackUsed,
            'idempotent_replay' => true,
        ];
    }

    private function recordAttemptOrderResult(
        SubscriptionPayment $payment,
        SubscriptionPaymentAttempt $attempt,
        GatewayOrderResult $result,
        ?CarbonImmutable $atUtc = null,
    ): SubscriptionPaymentAttempt {
        return $this->ledger->withBusinessLock((string) $payment->business_id, function ($business, CarbonImmutable $nowUtc) use (
            $payment,
            $attempt,
            $result,
        ): SubscriptionPaymentAttempt {
            $lockedAttempt = SubscriptionPaymentAttempt::query()->where('id', (string) $attempt->id)->lockForUpdate()->firstOrFail();

            $lockedAttempt->external_order_id = $result->externalOrderId;
            $lockedAttempt->external_transaction_id = $result->externalTransactionId;
            $lockedAttempt->failure_classification = $result->failureClassification;
            $lockedAttempt->error_code = $result->errorCode;
            $lockedAttempt->error_message = $result->errorMessage;
            $lockedAttempt->is_ambiguous = $result->isAmbiguous;
            $lockedAttempt->gateway_response_payload = [
                'checkout_payload' => $result->checkoutPayload,
                'raw' => $result->rawResponse,
            ];

            if ($result->succeeded) {
                $lockedAttempt->attempt_status = SubscriptionPaymentAttempt::STATUS_INITIATED;
            } elseif ($result->failureClassification === SubscriptionPaymentAttempt::FAILURE_CUSTOMER_DECLINED) {
                $lockedAttempt->attempt_status = SubscriptionPaymentAttempt::STATUS_CUSTOMER_DECLINED;
            } elseif ($result->isAmbiguous || $result->failureClassification === SubscriptionPaymentAttempt::FAILURE_GATEWAY_TIMEOUT) {
                $lockedAttempt->attempt_status = SubscriptionPaymentAttempt::STATUS_TIMED_OUT;
            } else {
                $lockedAttempt->attempt_status = SubscriptionPaymentAttempt::STATUS_TECHNICAL_FAILURE;
            }

            $lockedAttempt->save();

            $this->ledger->recordPaymentEvent(
                payment: $payment,
                fromStatus: $payment->status,
                toStatus: $payment->status,
                actorType: SubscriptionAuditLog::ACTOR_GATEWAY,
                actorId: $lockedAttempt->gateway_provider,
                externalReference: $result->externalOrderId,
                reason: $result->succeeded
                    ? "Gateway order created via {$lockedAttempt->gateway_provider}"
                    : ($result->errorMessage ?? "Gateway {$lockedAttempt->gateway_provider} attempt failed"),
                payload: [
                    'attempt_id' => (string) $lockedAttempt->id,
                    'attempt_number' => (int) $lockedAttempt->attempt_number,
                    'attempt_status' => $lockedAttempt->attempt_status,
                    'failure_classification' => $lockedAttempt->failure_classification,
                    'is_ambiguous' => $lockedAttempt->is_ambiguous,
                ],
                occurredAtUtc: $nowUtc,
            );

            return $lockedAttempt->fresh();
        }, $atUtc);
    }

    /**
     * @param  list<string>  $enabledProviders
     * @param  list<string>  $excludedProviders
     */
    private function findNextFallbackProvider(array $enabledProviders, array $excludedProviders): ?string
    {
        $excluded = array_flip(array_map(
            static fn (string $provider): string => strtoupper(trim($provider)),
            $excludedProviders
        ));

        foreach ($enabledProviders as $provider) {
            if (! isset($excluded[strtoupper(trim($provider))])) {
                return $provider;
            }
        }

        return null;
    }

    /**
     * Lock all attempts for a payment in deterministic order inside an active business lock.
     *
     * @return Collection<int, SubscriptionPaymentAttempt>
     */
    private function loadLockedPaymentAttempts(string $paymentId): Collection
    {
        return SubscriptionPaymentAttempt::query()
            ->where('subscription_payment_id', $paymentId)
            ->orderBy('attempt_number')
            ->orderBy('id')
            ->lockForUpdate()
            ->get();
    }

    /**
     * An attempt is superseded if a higher-numbered attempt or fallback child exists
     * (either strictly viable or higher in attempt sequence).
     *
     * @param  Collection<int, SubscriptionPaymentAttempt>  $attempts
     */
    private function isAttemptSuperseded(Collection $attempts, SubscriptionPaymentAttempt $target): bool
    {
        $maxAttemptNumber = (int) ($attempts->max('attempt_number') ?? $target->attempt_number);

        foreach ($attempts as $candidate) {
            if ((string) $candidate->id === (string) $target->id) {
                continue;
            }

            $isFallbackChild = (string) ($candidate->fallback_from_attempt_id ?? '') === (string) $target->id;
            $isHigherNumber = (int) $candidate->attempt_number > (int) $target->attempt_number;

            if (! $isFallbackChild && ! $isHigherNumber) {
                continue;
            }

            $isViable = in_array(strtoupper((string) $candidate->attempt_status), [
                SubscriptionPaymentAttempt::STATUS_INITIATED,
                SubscriptionPaymentAttempt::STATUS_RECONCILING,
                SubscriptionPaymentAttempt::STATUS_TIMED_OUT,
                SubscriptionPaymentAttempt::STATUS_VERIFIED,
            ], true);

            if ($isViable || (int) $target->attempt_number < $maxAttemptNumber) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  Collection<int, SubscriptionPaymentAttempt>  $attempts
     * @return array<string, mixed>
     */
    private function supersededAttemptEventPayload(
        Collection $attempts,
        SubscriptionPaymentAttempt $superseded,
        ?string $failureClassification,
    ): array {
        $latest = $attempts->sortByDesc('attempt_number')->first();

        return [
            'superseded_attempt_id' => (string) $superseded->id,
            'superseded_attempt_number' => (int) $superseded->attempt_number,
            'superseded_provider' => (string) $superseded->gateway_provider,
            'failure_classification' => $failureClassification,
            'latest_attempt_id' => $latest ? (string) $latest->id : null,
            'latest_attempt_number' => $latest ? (int) $latest->attempt_number : null,
            'latest_attempt_status' => $latest ? (string) $latest->attempt_status : null,
        ];
    }

    private function updateAttemptFailureMetadataLocked(
        SubscriptionPaymentAttempt $lockedAttempt,
        ?string $failureClassification,
        ?string $externalTransactionId,
        ?string $failureReason,
        CarbonImmutable $nowUtc,
        ?string $errorCode = null,
    ): void {
        // Never downgrade or erase capture metadata on an already-verified attempt.
        if (strtoupper((string) $lockedAttempt->attempt_status) === SubscriptionPaymentAttempt::STATUS_VERIFIED) {
            return;
        }

        $lockedAttempt->attempt_status = $failureClassification === SubscriptionPaymentAttempt::FAILURE_CUSTOMER_DECLINED
            ? SubscriptionPaymentAttempt::STATUS_CUSTOMER_DECLINED
            : SubscriptionPaymentAttempt::STATUS_TECHNICAL_FAILURE;
        $lockedAttempt->failure_classification = $failureClassification ?? $lockedAttempt->failure_classification;
        $lockedAttempt->external_transaction_id = $externalTransactionId ?? $lockedAttempt->external_transaction_id;
        if ($errorCode !== null) {
            $lockedAttempt->error_code = $errorCode;
        }
        $lockedAttempt->error_message = $failureReason ?? $lockedAttempt->error_message;
        $lockedAttempt->is_ambiguous = false;
        $lockedAttempt->reconciled_at = $nowUtc;
        $lockedAttempt->save();
    }

    /**
     * Preserve evidence of conflicting successful captures without mutating the verified payment/entitlement.
     *
     * @param  array<string, mixed>  $rawPayload
     * @return array<string, mixed>
     */
    private function recordConflictingCaptureLocked(
        SubscriptionPayment $lockedPayment,
        SubscriptionPaymentAttempt $lockedAttempt,
        ?SubscriptionPaymentAttempt $verifiedAttempt,
        string $provider,
        ?string $externalOrderId,
        ?string $externalTransactionId,
        ?int $amountPaise,
        ?string $currency,
        string $actorId,
        array $rawPayload,
        CarbonImmutable $nowUtc,
        string $actorType = SubscriptionAuditLog::ACTOR_GATEWAY,
    ): array {
        $payload = is_array($lockedAttempt->gateway_response_payload) ? $lockedAttempt->gateway_response_payload : [];
        $conflicts = is_array($payload['conflicting_captures'] ?? null) ? $payload['conflicting_captures'] : [];
        $conflicts[] = [
            'provider' => $provider,
            'external_order_id' => $externalOrderId,
            'external_transaction_id' => $externalTransactionId,
            'amount_paise' => $amountPaise,
            'currency' => $currency,
            'recorded_at' => $nowUtc->toIso8601String(),
            'raw' => $rawPayload,
        ];
        $payload['conflicting_captures'] = $conflicts;
        $lockedAttempt->gateway_response_payload = $payload;

        $isDistinctAttempt = $verifiedAttempt === null || (string) $verifiedAttempt->id !== (string) $lockedAttempt->id;
        if ($isDistinctAttempt && strtoupper((string) $lockedAttempt->attempt_status) !== SubscriptionPaymentAttempt::STATUS_VERIFIED) {
            $lockedAttempt->attempt_status = SubscriptionPaymentAttempt::STATUS_RECONCILING;
            $lockedAttempt->is_ambiguous = true;
            $lockedAttempt->external_transaction_id = $externalTransactionId ?? $lockedAttempt->external_transaction_id;
            $lockedAttempt->error_code = 'WEBHOOK_CONFLICT_ALREADY_VERIFIED';
            $lockedAttempt->error_message = 'Conflicting capture received after payment was already verified; manual reconciliation required.';
            $lockedAttempt->reconciled_at = $nowUtc;
        }
        $lockedAttempt->save();

        $this->ledger->recordPaymentEvent(
            payment: $lockedPayment,
            fromStatus: SubscriptionPayment::STATUS_VERIFIED,
            toStatus: SubscriptionPayment::STATUS_VERIFIED,
            actorType: $actorType,
            actorId: $actorId,
            externalReference: $externalTransactionId ?? $externalOrderId,
            reason: 'Conflicting successful capture received for already-verified payment; manual reconciliation required',
            payload: [
                'winning_attempt_id' => $verifiedAttempt ? (string) $verifiedAttempt->id : null,
                'winning_gateway_provider' => (string) $lockedPayment->gateway_provider,
                'winning_payment_reference' => (string) ($lockedPayment->payment_reference ?? ''),
                'conflicting_attempt_id' => (string) $lockedAttempt->id,
                'conflicting_attempt_number' => (int) $lockedAttempt->attempt_number,
                'conflicting_gateway_provider' => $provider,
                'conflicting_order_id' => $externalOrderId,
                'conflicting_transaction_id' => $externalTransactionId,
                'manual_reconciliation_required' => true,
            ],
            occurredAtUtc: $nowUtc,
        );

        $this->ledger->recordAudit(
            businessId: (string) $lockedPayment->business_id,
            eventType: 'PAYMENT_CAPTURE_CONFLICT_DETECTED',
            actorType: $actorType,
            actorId: $actorId,
            businessSubscriptionId: $lockedPayment->business_subscription_id ? (string) $lockedPayment->business_subscription_id : null,
            paymentId: (string) $lockedPayment->id,
            reason: 'Conflicting successful gateway capture detected on already-verified payment',
            previousState: [
                'payment_reference' => (string) ($lockedPayment->payment_reference ?? ''),
                'gateway_provider' => (string) $lockedPayment->gateway_provider,
                'winning_attempt_id' => $verifiedAttempt ? (string) $verifiedAttempt->id : null,
            ],
            newState: [
                'conflicting_attempt_id' => (string) $lockedAttempt->id,
                'conflicting_attempt_number' => (int) $lockedAttempt->attempt_number,
                'conflicting_provider' => $provider,
                'conflicting_order_id' => $externalOrderId,
                'conflicting_transaction_id' => $externalTransactionId,
                'manual_reconciliation_required' => true,
            ],
            occurredAtUtc: $nowUtc,
        );

        return [
            '__conflict_exception' => [
                'message' => 'Payment is already verified; conflicting capture evidence preserved for manual reconciliation.',
                'code' => 'WEBHOOK_CONFLICT_ALREADY_VERIFIED',
                'status' => 409,
                'details' => [
                    'payment_id' => (string) $lockedPayment->id,
                    'winning_payment_reference' => (string) ($lockedPayment->payment_reference ?? ''),
                    'winning_attempt_id' => $verifiedAttempt ? (string) $verifiedAttempt->id : null,
                    'conflicting_attempt_id' => (string) $lockedAttempt->id,
                    'conflicting_transaction_id' => $externalTransactionId,
                    'manual_reconciliation_required' => true,
                ],
            ],
        ];
    }

    /**
     * Preserve late-capture evidence on terminal non-verified payments before returning a safe 409 outside the lock.
     *
     * @param  array<string, mixed>  $rawPayload
     * @return array<string, mixed>
     */
    private function recordLateCaptureOnTerminalPaymentLocked(
        SubscriptionPayment $lockedPayment,
        SubscriptionPaymentAttempt $lockedAttempt,
        string $currentStatus,
        string $provider,
        ?string $externalOrderId,
        ?string $externalTransactionId,
        ?int $amountPaise,
        ?string $currency,
        string $actorType,
        string $actorId,
        array $rawPayload,
        string $errorCode,
        string $message,
        string $reason,
        CarbonImmutable $nowUtc,
    ): array {
        $payload = is_array($lockedAttempt->gateway_response_payload) ? $lockedAttempt->gateway_response_payload : [];
        $lateCaptures = is_array($payload['late_captures'] ?? null) ? $payload['late_captures'] : [];
        $lateCaptures[] = [
            'provider' => $provider,
            'external_order_id' => $externalOrderId,
            'external_transaction_id' => $externalTransactionId,
            'amount_paise' => $amountPaise,
            'currency' => $currency,
            'recorded_at' => $nowUtc->toIso8601String(),
            'raw' => $rawPayload,
        ];
        $payload['late_captures'] = $lateCaptures;
        $lockedAttempt->gateway_response_payload = $payload;
        $lockedAttempt->external_transaction_id = $lockedAttempt->external_transaction_id ?? $externalTransactionId;
        $lockedAttempt->is_ambiguous = true;
        $lockedAttempt->error_code = $errorCode;
        $lockedAttempt->error_message = $message;
        $lockedAttempt->reconciled_at = $nowUtc;
        $lockedAttempt->save();

        $this->ledger->recordPaymentEvent(
            payment: $lockedPayment,
            fromStatus: $currentStatus,
            toStatus: $currentStatus,
            actorType: $actorType,
            actorId: $actorId,
            externalReference: $externalTransactionId ?? $externalOrderId,
            reason: $reason,
            payload: [
                'attempt_id' => (string) $lockedAttempt->id,
                'attempt_number' => (int) $lockedAttempt->attempt_number,
                'provider' => $provider,
                'external_order_id' => $externalOrderId,
                'external_transaction_id' => $externalTransactionId,
                'payment_status' => $currentStatus,
                'manual_reconciliation_required' => true,
            ],
            occurredAtUtc: $nowUtc,
        );

        $this->ledger->recordAudit(
            businessId: (string) $lockedPayment->business_id,
            eventType: 'PAYMENT_LATE_CAPTURE_ON_TERMINAL_STATE',
            actorType: $actorType,
            actorId: $actorId,
            businessSubscriptionId: $lockedPayment->business_subscription_id ? (string) $lockedPayment->business_subscription_id : null,
            paymentId: (string) $lockedPayment->id,
            reason: $reason,
            previousState: [
                'payment_status' => $currentStatus,
                'payment_reference' => $lockedPayment->payment_reference,
                'gateway_provider' => $lockedPayment->gateway_provider,
            ],
            newState: [
                'attempt_id' => (string) $lockedAttempt->id,
                'attempt_number' => (int) $lockedAttempt->attempt_number,
                'provider' => $provider,
                'external_order_id' => $externalOrderId,
                'external_transaction_id' => $externalTransactionId,
                'manual_reconciliation_required' => true,
            ],
            occurredAtUtc: $nowUtc,
        );

        return [
            '__conflict_exception' => [
                'message' => $message,
                'code' => $errorCode,
                'status' => 409,
                'details' => [
                    'payment_id' => (string) $lockedPayment->id,
                    'payment_status' => $currentStatus,
                    'attempt_id' => (string) $lockedAttempt->id,
                    'external_transaction_id' => $externalTransactionId,
                    'manual_reconciliation_required' => true,
                ],
            ],
        ];
    }

    /**
     * Preserve evidence of a conflicting failure/non-capture webhook arriving for the winning attempt
     * after verification, leaving the verified payment, attempt, and entitlement untouched.
     *
     * @return array<string, mixed>
     */
    private function recordConflictingFailureAfterVerifiedLocked(
        SubscriptionPayment $lockedPayment,
        SubscriptionPaymentAttempt $lockedAttempt,
        GatewayWebhookEvent $event,
        CarbonImmutable $nowUtc,
    ): array {
        $payload = is_array($lockedAttempt->gateway_response_payload) ? $lockedAttempt->gateway_response_payload : [];
        $conflicts = is_array($payload['conflicting_failure_notifications'] ?? null)
            ? $payload['conflicting_failure_notifications']
            : [];
        $conflicts[] = [
            'provider' => $event->provider,
            'event_status' => $event->status,
            'external_order_id' => $event->externalOrderId,
            'external_transaction_id' => $event->externalTransactionId,
            'failure_classification' => $event->failureClassification,
            'failure_reason' => $event->failureReason,
            'recorded_at' => $nowUtc->toIso8601String(),
            'raw' => $event->rawPayload,
        ];
        $payload['conflicting_failure_notifications'] = $conflicts;
        $lockedAttempt->gateway_response_payload = $payload;
        $lockedAttempt->save();

        $this->ledger->recordPaymentEvent(
            payment: $lockedPayment,
            fromStatus: SubscriptionPayment::STATUS_VERIFIED,
            toStatus: SubscriptionPayment::STATUS_VERIFIED,
            actorType: SubscriptionAuditLog::ACTOR_GATEWAY,
            actorId: $event->provider.'_WEBHOOK',
            externalReference: $event->externalTransactionId ?? $event->externalOrderId,
            reason: 'Rejected conflicting webhook on already-verified winning attempt; entitlement preserved',
            payload: [
                'winning_attempt_id' => (string) $lockedAttempt->id,
                'winning_payment_reference' => (string) ($lockedPayment->payment_reference ?? ''),
                'incoming_status' => $event->status,
                'failure_classification' => $event->failureClassification,
                'failure_reason' => $event->failureReason,
            ],
            occurredAtUtc: $nowUtc,
        );

        $this->ledger->recordAudit(
            businessId: (string) $lockedPayment->business_id,
            eventType: 'PAYMENT_CONFLICTING_WEBHOOK_AFTER_VERIFICATION',
            actorType: SubscriptionAuditLog::ACTOR_GATEWAY,
            actorId: $event->provider.'_WEBHOOK',
            businessSubscriptionId: $lockedPayment->business_subscription_id ? (string) $lockedPayment->business_subscription_id : null,
            paymentId: (string) $lockedPayment->id,
            reason: 'Conflicting non-capture webhook received for verified winning attempt; verified state preserved',
            previousState: [
                'payment_status' => SubscriptionPayment::STATUS_VERIFIED,
                'payment_reference' => (string) ($lockedPayment->payment_reference ?? ''),
                'winning_attempt_id' => (string) $lockedAttempt->id,
            ],
            newState: [
                'payment_status' => SubscriptionPayment::STATUS_VERIFIED,
                'incoming_status' => $event->status,
                'external_transaction_id' => $event->externalTransactionId,
                'failure_classification' => $event->failureClassification,
                'preserved_verified_entitlement' => true,
            ],
            occurredAtUtc: $nowUtc,
        );

        return [
            '__conflict_exception' => [
                'message' => 'Payment is already verified; conflicting webhook notification rejected.',
                'code' => 'WEBHOOK_CONFLICT_ALREADY_VERIFIED',
                'status' => 409,
                'details' => [
                    'payment_id' => (string) $lockedPayment->id,
                    'winning_attempt_id' => (string) $lockedAttempt->id,
                    'winning_payment_reference' => (string) ($lockedPayment->payment_reference ?? ''),
                    'conflicting_transaction_id' => $event->externalTransactionId,
                ],
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $txResult
     */
    private function throwIfConflictException(array $txResult): void
    {
        if (! isset($txResult['__conflict_exception']) || ! is_array($txResult['__conflict_exception'])) {
            return;
        }

        $conflict = $txResult['__conflict_exception'];

        throw new SubscriptionException(
            (string) ($conflict['message'] ?? 'Payment conflict detected.'),
            (string) ($conflict['code'] ?? 'WEBHOOK_CONFLICT_ALREADY_VERIFIED'),
            (int) ($conflict['status'] ?? 409),
            is_array($conflict['details'] ?? null) ? $conflict['details'] : [],
        );
    }
}
