<?php

namespace App\Services\Subscription;

use App\Http\Controllers\Api\V1\BusinessController;
use App\Jobs\SendFcmNotificationJob;
use App\Mail\SubscriptionBillMail;
use App\Mail\SubscriptionEndingMail;
use App\Models\Business;
use App\Models\BusinessSubscription;
use App\Models\SubscriptionPayment;
use App\Models\User;
use App\Services\Email\EmailManagerService;
use App\Services\Email\EmailSanitizer;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

/**
 * Dispatches subscription lifecycle alerts (expiring soon, natural expiry, queued activation,
 * payment activation, status changes) across In-App notifications, FCM, and registered Email.
 */
class SubscriptionNotificationService
{
    public function __construct(
        private readonly SubscriptionLifecycleService $lifecycle,
        private readonly SubscriptionUpgradeAdvisorService $upgradeAdvisor,
    ) {}

    /**
     * Scan active/due subscriptions for expiry reminders, process natural expiries,
     * and run daily usage-based upgrade advisories.
     *
     * @return array{expiring_notified: int, expired_notified: int, upgrade_recommended: int}
     */
    public function dispatchScheduledAlerts(?CarbonImmutable $atUtc = null): array
    {
        if (! Schema::hasTable('business_subscriptions')) {
            return ['expiring_notified' => 0, 'expired_notified' => 0, 'upgrade_recommended' => 0];
        }

        $nowUtc = ($atUtc ?? CarbonImmutable::now('UTC'))->utc();
        $expiringNotified = 0;
        $expiredNotified = 0;
        $upgradeRecommended = 0;

        $activeSubs = BusinessSubscription::query()
            ->where('status', BusinessSubscription::STATUS_ACTIVE)
            ->get();

        foreach ($activeSubs as $sub) {
            if ($sub->expires_at !== null && $nowUtc->gte($sub->expires_at)) {
                $nextActive = $this->lifecycle->processNaturalExpiry((string) $sub->business_id, $nowUtc);
                $this->notifyExpiredOrTransitioned($sub, $nextActive);
                $expiredNotified++;

                continue;
            }

            if ($sub->expires_at !== null && ! $sub->isPerpetualSnapshot()) {
                $secondsLeft = $nowUtc->diffInSeconds($sub->expires_at, false);
                $window = match (true) {
                    $secondsLeft > 0 && $secondsLeft <= 86400 => '1d',
                    $secondsLeft > 86400 && $secondsLeft <= (3 * 86400) => '3d',
                    $secondsLeft > (3 * 86400) && $secondsLeft <= (7 * 86400) => '7d',
                    default => null,
                };

                if ($window !== null && $this->notifyExpiringSoon($sub, $window, $nowUtc)) {
                    $expiringNotified++;
                }
            }

            try {
                if ($this->upgradeAdvisor->evaluateAndNotify((string) $sub->business_id, null, $nowUtc) !== null) {
                    $upgradeRecommended++;
                }
            } catch (\Throwable $e) {
                Log::warning("Upgrade advisor failed for business [{$sub->business_id}]: ".$e->getMessage());
            }
        }

        return [
            'expiring_notified' => $expiringNotified,
            'expired_notified' => $expiredNotified,
            'upgrade_recommended' => $upgradeRecommended,
        ];
    }

    public function notifySubscriptionActivated(BusinessSubscription $subscription, string $sourceLabel = 'Payment verified'): void
    {
        $businessName = $this->resolveBusinessName((string) $subscription->business_id);
        $expiresNote = $subscription->expires_at
            ? ' Valid until '.$subscription->expires_at->setTimezone('Asia/Kolkata')->format('d M Y, h:i A').' IST.'
            : ' Perpetual enterprise license.';

        $statusUpper = strtoupper((string) $subscription->status);
        $title = $statusUpper === BusinessSubscription::STATUS_ACTIVE
            ? "Subscription Active: {$subscription->plan_name_snapshot}"
            : "Plan Queued: {$subscription->plan_name_snapshot}";
        $body = $statusUpper === BusinessSubscription::STATUS_ACTIVE
            ? "{$sourceLabel}. {$subscription->plan_name_snapshot} is now active for {$businessName}.{$expiresNote}"
            : "{$sourceLabel}. {$subscription->plan_name_snapshot} has been added to your queue for {$businessName}.";

        SendFcmNotificationJob::dispatch(
            null,
            null,
            $title,
            $body,
            [
                'target_screen' => 'subscription',
                'category' => 'SUBSCRIPTION',
                'type' => 'subscription_activated',
                'business_id' => (string) $subscription->business_id,
                'subscription_id' => (string) $subscription->id,
                'plan_id' => (string) $subscription->plan_id,
                'status' => $statusUpper,
                'dedupe_key' => "sub_activated:{$subscription->id}:{$statusUpper}",
                'dedupe_hours' => '1',
            ],
            (string) $subscription->business_id
        );

        // Send a billing receipt + PDF once per purchased/activated subscription (skip pure plan switches without purchase).
        if (! str_contains(strtolower($sourceLabel), 'switched')) {
            $this->sendSubscriptionBillToOwners($subscription, $sourceLabel, $businessName);
        }
    }

    public function sendSubscriptionBillToOwners(
        BusinessSubscription $subscription,
        string $sourceLabel = 'Payment verified',
        ?string $resolvedBusinessName = null,
    ): void {
        $dedupeKey = "sub_bill_email:{$subscription->id}";
        if (! Cache::add($dedupeKey, true, now()->addDays(30))) {
            return;
        }

        $businessId = (string) $subscription->business_id;
        $businessName = $resolvedBusinessName ?? $this->resolveBusinessName($businessId);
        $statusUpper = strtoupper((string) $subscription->status);

        $payment = Schema::hasTable('subscription_payments')
            ? SubscriptionPayment::query()
                ->where('business_subscription_id', (string) $subscription->id)
                ->orderByDesc('paid_at')
                ->orderByDesc('created_at')
                ->first()
            : null;

        $amountPaise = (int) ($payment?->amount_paise ?? $subscription->price_paise_snapshot ?? 0);
        $currency = strtoupper(trim((string) ($payment?->currency ?? $subscription->currency_snapshot ?? 'INR')));
        $amountFormatted = $currency.' '.number_format($amountPaise / 100, 2);

        $purchasedAt = $payment?->paid_at
            ?? $subscription->purchased_at
            ?? $subscription->activated_at
            ?? $subscription->starts_at
            ?? $subscription->created_at
            ?? CarbonImmutable::now('UTC');
        $purchasedAtFormatted = $purchasedAt->setTimezone('Asia/Kolkata')->format('d M Y, h:i A').' IST';

        $validFromFormatted = $subscription->starts_at
            ? $subscription->starts_at->setTimezone('Asia/Kolkata')->format('d M Y, h:i A').' IST'
            : ($statusUpper === BusinessSubscription::STATUS_ACTIVE
                ? $purchasedAtFormatted
                : 'Upon activation after current active plan ends');

        if ($subscription->isPerpetualSnapshot()) {
            $validUntilFormatted = 'Perpetual License (No Expiry)';
        } elseif ($subscription->expires_at !== null) {
            $validUntilFormatted = $subscription->expires_at->setTimezone('Asia/Kolkata')->format('d M Y, h:i A').' IST';
        } else {
            $days = max(1, (int) round(((int) ($subscription->duration_seconds_snapshot ?? 0)) / 86400));
            $validUntilFormatted = "{$days} days from activation (Queued)";
        }

        $statusLabel = match (true) {
            $subscription->isPerpetualSnapshot() && $statusUpper === BusinessSubscription::STATUS_ACTIVE => 'Active (Perpetual)',
            $statusUpper === BusinessSubscription::STATUS_ACTIVE => 'Active',
            $statusUpper === BusinessSubscription::STATUS_SCHEDULED,
            $statusUpper === BusinessSubscription::STATUS_UNUSED => 'Queued',
            default => ucfirst(strtolower($statusUpper)),
        };

        $billNumber = 'SUB-'.strtoupper(substr(str_replace('-', '', (string) $subscription->id), 0, 10));
        $paymentReference = trim((string) ($payment?->payment_reference ?? ''));
        if ($paymentReference === '') {
            $paymentReference = 'SUB-'.strtoupper(substr(str_replace('-', '', (string) $subscription->id), 0, 8));
        }
        $gatewayLabel = trim((string) ($payment?->gateway_provider ?? $subscription->source_channel ?? 'NubiBilling'));
        $businessLogoDataUri = $this->resolveBusinessLogoDataUri($businessId);

        $anyAccepted = false;
        $attempted = 0;

        foreach ($this->resolveBusinessOwners($businessId) as $owner) {
            if (empty($owner->email) || ! filter_var($owner->email, FILTER_VALIDATE_EMAIL)) {
                continue;
            }

            $attempted++;
            try {
                $result = app(EmailManagerService::class)->send(
                    'info',
                    (string) $owner->email,
                    new SubscriptionBillMail(
                        recipientName: (string) ($owner->name ?: 'Business Owner'),
                        businessName: $businessName,
                        planName: (string) $subscription->plan_name_snapshot,
                        billNumber: $billNumber,
                        amountFormatted: $amountFormatted,
                        purchasedAtFormatted: $purchasedAtFormatted,
                        validFromFormatted: $validFromFormatted,
                        validUntilFormatted: $validUntilFormatted,
                        statusLabel: $statusLabel,
                        paymentReference: $paymentReference,
                        gatewayLabel: $gatewayLabel,
                        sourceLabel: $sourceLabel,
                        subscriptionId: (string) $subscription->id,
                        businessLogoDataUri: $businessLogoDataUri,
                    ),
                    [
                        'category' => 'SUBSCRIPTION_BILL',
                        'idempotency_key' => "sub_bill:{$subscription->id}:".EmailSanitizer::hashEmail((string) $owner->email),
                        'business_id' => $businessId,
                        'user_id' => (string) $owner->id,
                        'related_type' => 'business_subscription',
                        'related_id' => (string) $subscription->id,
                        'throw_on_failure' => true,
                    ]
                );
                if ($result['accepted'] || $result['duplicate_skipped']) {
                    $anyAccepted = true;
                }
            } catch (\Throwable $e) {
                Log::warning("SMTP failure sending subscription bill email to [{$owner->email}]: ".$e->getMessage());
            }
        }

        // Release cache dedupe lock if every SMTP attempt failed so a subsequent trigger/retry is not permanently dropped.
        if ($attempted > 0 && ! $anyAccepted) {
            Cache::forget($dedupeKey);
        }
    }

    public function notifySubscriptionStatusChanged(
        BusinessSubscription $subscription,
        string $type,
        string $title,
        string $body,
    ): void {
        SendFcmNotificationJob::dispatch(
            null,
            null,
            $title,
            $body,
            [
                'target_screen' => 'subscription',
                'category' => 'SUBSCRIPTION',
                'type' => $type,
                'business_id' => (string) $subscription->business_id,
                'subscription_id' => (string) $subscription->id,
                'status' => (string) $subscription->status,
            ],
            (string) $subscription->business_id
        );
    }

    private function notifyExpiringSoon(BusinessSubscription $sub, string $window, CarbonImmutable $nowUtc): bool
    {
        $dedupeKey = "sub_expiring:{$sub->id}:{$window}";
        if ($this->alreadyNotifiedRecently($dedupeKey, 168)) {
            return false;
        }

        $businessId = (string) $sub->business_id;
        $businessName = $this->resolveBusinessName($businessId);
        $queuedPlanName = $this->nextQueuedPlanName($businessId);
        $daysLeft = max(1, (int) ceil($nowUtc->diffInSeconds($sub->expires_at, false) / 86400));
        $expiresFormatted = $sub->expires_at->setTimezone('Asia/Kolkata')->format('d M Y, h:i A').' IST';

        $title = $daysLeft <= 1
            ? "Subscription Ends Tomorrow: {$sub->plan_name_snapshot}"
            : "Subscription Ending in {$daysLeft} Days";
        $queuedNote = $queuedPlanName !== null
            ? " Your queued plan ({$queuedPlanName}) will activate automatically."
            : ' Tap to renew or upgrade now so billing continues without interruption.';
        $body = "{$sub->plan_name_snapshot} for {$businessName} ends on {$expiresFormatted}.{$queuedNote}";

        SendFcmNotificationJob::dispatch(
            null,
            null,
            $title,
            $body,
            [
                'target_screen' => 'subscription',
                'category' => 'SUBSCRIPTION',
                'type' => 'subscription_expiring',
                'business_id' => $businessId,
                'subscription_id' => (string) $sub->id,
                'days_remaining' => (string) $daysLeft,
                'expires_at' => $sub->expires_at->toIso8601String(),
                'dedupe_key' => $dedupeKey,
                'dedupe_hours' => '168',
            ],
            $businessId
        );

        $this->sendSubscriptionEmailToOwners(
            businessId: $businessId,
            businessName: $businessName,
            planName: (string) $sub->plan_name_snapshot,
            statusType: 'expiring_soon',
            expiresAtFormatted: $expiresFormatted,
            daysRemaining: $daysLeft,
            queuedPlanName: $queuedPlanName,
            subscriptionId: (string) $sub->id,
            idempotencyPrefix: $dedupeKey,
        );

        return true;
    }

    private function notifyExpiredOrTransitioned(BusinessSubscription $expiredSub, ?BusinessSubscription $nextActive): void
    {
        $dedupeKey = "sub_expired:{$expiredSub->id}";
        if ($this->alreadyNotifiedRecently($dedupeKey, 168)) {
            return;
        }

        $businessId = (string) $expiredSub->business_id;
        $businessName = $this->resolveBusinessName($businessId);
        $expiresFormatted = $expiredSub->expires_at
            ? $expiredSub->expires_at->setTimezone('Asia/Kolkata')->format('d M Y, h:i A').' IST'
            : null;

        $hasNext = $nextActive !== null && (string) $nextActive->id !== (string) $expiredSub->id;
        $nextName = $hasNext ? (string) $nextActive->plan_name_snapshot : null;

        $title = $hasNext
            ? "Queued Plan Activated: {$nextName}"
            : "Subscription Expired: {$expiredSub->plan_name_snapshot}";
        $body = $hasNext
            ? "{$expiredSub->plan_name_snapshot} ended for {$businessName} and your queued plan {$nextName} is now active."
            : "Your {$expiredSub->plan_name_snapshot} plan for {$businessName} has expired. Tap to renew and restore full ERP access.";

        SendFcmNotificationJob::dispatch(
            null,
            null,
            $title,
            $body,
            [
                'target_screen' => 'subscription',
                'category' => 'SUBSCRIPTION',
                'type' => $hasNext ? 'subscription_activated' : 'subscription_expired',
                'business_id' => $businessId,
                'subscription_id' => (string) ($nextActive?->id ?? $expiredSub->id),
                'dedupe_key' => $dedupeKey,
                'dedupe_hours' => '168',
            ],
            $businessId
        );

        $this->sendSubscriptionEmailToOwners(
            businessId: $businessId,
            businessName: $businessName,
            planName: (string) $expiredSub->plan_name_snapshot,
            statusType: $hasNext ? 'queued_activated' : 'expired',
            expiresAtFormatted: $expiresFormatted,
            daysRemaining: 0,
            queuedPlanName: $nextName,
            subscriptionId: (string) ($nextActive?->id ?? $expiredSub->id),
            idempotencyPrefix: $dedupeKey,
        );
    }

    private function sendSubscriptionEmailToOwners(
        string $businessId,
        string $businessName,
        string $planName,
        string $statusType,
        ?string $expiresAtFormatted,
        ?int $daysRemaining,
        ?string $queuedPlanName,
        ?string $subscriptionId = null,
        ?string $idempotencyPrefix = null,
    ): void {
        foreach ($this->resolveBusinessOwners($businessId) as $owner) {
            if (empty($owner->email) || ! filter_var($owner->email, FILTER_VALIDATE_EMAIL)) {
                continue;
            }

            try {
                app(EmailManagerService::class)->send(
                    'info',
                    (string) $owner->email,
                    new SubscriptionEndingMail(
                        recipientName: (string) ($owner->name ?: 'Business Owner'),
                        businessName: $businessName,
                        planName: $planName,
                        statusType: $statusType,
                        expiresAtFormatted: $expiresAtFormatted,
                        daysRemaining: $daysRemaining,
                        queuedPlanName: $queuedPlanName,
                    ),
                    [
                        'category' => 'SUBSCRIPTION_LIFECYCLE',
                        'idempotency_key' => $idempotencyPrefix !== null
                            ? "{$idempotencyPrefix}:".EmailSanitizer::hashEmail((string) $owner->email)
                            : null,
                        'business_id' => $businessId,
                        'user_id' => (string) $owner->id,
                        'related_type' => 'business_subscription',
                        'related_id' => $subscriptionId,
                        'throw_on_failure' => true,
                    ]
                );
            } catch (\Throwable $e) {
                Log::warning("SMTP failure sending subscription email to [{$owner->email}]: ".$e->getMessage());
            }
        }
    }

    /**
     * @return list<User>
     */
    private function resolveBusinessOwners(string $businessId): array
    {
        $ownerIds = [];

        if (Schema::hasTable('businesses')) {
            $biz = Business::query()->where('id', $businessId)->first();
            if ($biz) {
                if (! empty($biz->owner_uid)) {
                    $ownerIds[] = (string) $biz->owner_uid;
                }
                $payload = is_array($biz->payload)
                    ? $biz->payload
                    : (json_decode((string) ($biz->payload ?? ''), true) ?: []);
                $fields = $payload['fields'] ?? [];
                $ownerUid = $fields['ownerUid'] ?? null;
                if (is_array($ownerUid)) {
                    $ownerUid = $ownerUid['stringValue'] ?? null;
                }
                if (is_string($ownerUid) && $ownerUid !== '') {
                    $ownerIds[] = $ownerUid;
                }
            }
        }

        $query = User::query()
            ->where('is_deleted', 0)
            ->whereRaw("UPPER(COALESCE(role, 'USER')) != ?", ['STAFF']);

        if ($ownerIds !== []) {
            $query->where(function ($q) use ($ownerIds, $businessId): void {
                $q->whereIn('id', array_values(array_unique($ownerIds)))
                    ->orWhere('business_id', $businessId);
            });
        } else {
            $query->where('business_id', $businessId);
        }

        return $query->get()->all();
    }

    private function resolveBusinessName(string $businessId): string
    {
        if (! Schema::hasTable('businesses')) {
            return $businessId;
        }

        $row = DB::table('businesses')->where('id', $businessId)->first();
        if (! $row) {
            return $businessId;
        }

        $payload = json_decode((string) ($row->payload ?? ''), true) ?: [];
        $fields = $payload['fields'] ?? [];
        $name = $fields['businessName'] ?? $fields['name'] ?? $row->name ?? null;
        if (is_array($name)) {
            $name = $name['stringValue'] ?? null;
        }

        return is_string($name) && trim($name) !== '' ? trim($name) : $businessId;
    }

    private function resolveBusinessLogoDataUri(string $businessId): ?string
    {
        if (! Schema::hasTable('businesses')) {
            return null;
        }

        try {
            $snapshot = BusinessController::resolveActiveLogoSnapshot($businessId);
            $path = $snapshot['businessLogoPath'] ?? null;
            if (! is_string($path) || trim($path) === '') {
                return null;
            }

            $raw = null;
            if (Storage::disk('private')->exists($path)) {
                $raw = Storage::disk('private')->get($path);
            } elseif (Storage::disk('public')->exists($path)) {
                $raw = Storage::disk('public')->get($path);
            }

            if (! is_string($raw) || $raw === '') {
                return null;
            }

            $imgInfo = @getimagesizefromstring($raw);
            $mime = is_array($imgInfo) && ! empty($imgInfo['mime']) ? (string) $imgInfo['mime'] : 'image/png';

            return 'data:'.$mime.';base64,'.base64_encode($raw);
        } catch (\Throwable) {
            return null;
        }
    }

    private function nextQueuedPlanName(string $businessId): ?string
    {
        $next = BusinessSubscription::query()
            ->where('business_id', $businessId)
            ->whereIn('status', [
                BusinessSubscription::STATUS_SCHEDULED,
                BusinessSubscription::STATUS_UNUSED,
                BusinessSubscription::STATUS_PAUSED,
            ])
            ->orderBy('queue_sequence')
            ->first();

        return $next ? (string) $next->plan_name_snapshot : null;
    }

    private function alreadyNotifiedRecently(string $dedupeKey, int $hours): bool
    {
        if (! Schema::hasTable('user_notifications')) {
            return false;
        }

        return DB::table('user_notifications')
            ->where('dedupe_key', $dedupeKey)
            ->where('created_at', '>=', now()->subHours($hours))
            ->exists();
    }
}
