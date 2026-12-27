<?php

namespace App\Jobs;

use App\Services\FcmService;
use App\Services\InAppNotificationService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;

class SendFcmNotificationJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /**
     * @param  list<string>|null  $userIds
     * @param  array<string, mixed>  $data
     */
    public function __construct(
        public readonly ?array $userIds,
        public readonly ?string $topic,
        public readonly string $title,
        public readonly string $body,
        public readonly array $data = [],
        public readonly ?string $businessId = null,
        public readonly bool $persistInApp = true,
        public readonly bool $rethrowOnFailure = false,
    ) {}

    /**
     * @param  list<string>  $userIds
     * @param  array<string, mixed>  $data
     */
    public static function forUsers(
        array $userIds,
        string $title,
        string $body,
        array $data = [],
        bool $persistInApp = true,
    ): self {
        return new self($userIds, null, $title, $body, $data, null, $persistInApp);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function forBusiness(
        string $businessId,
        string $title,
        string $body,
        array $data = [],
        bool $persistInApp = true,
    ): self {
        return new self(null, null, $title, $body, $data, $businessId, $persistInApp);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function forTopic(
        string $topic,
        string $title,
        string $body,
        array $data = [],
        bool $persistInApp = true,
    ): self {
        return new self(null, $topic, $title, $body, $data, null, $persistInApp);
    }

    public function handle(FcmService $fcmService, ?InAppNotificationService $inApp = null): void
    {
        // Execution-time kill switch strictly for email monitoring FCM alerts (leaves all other notifications untouched)
        if (($this->data['category'] ?? '') === 'EMAIL_MONITORING'
            && (! (bool) config('mail.monitoring.enabled', false) || ! (bool) config('mail.monitoring.fcm_alerts_enabled', false))) {
            return;
        }

        $inAppService = $inApp ?? app(InAppNotificationService::class);
        $category = isset($this->data['category']) ? (string) $this->data['category'] : null;
        $dedupeKey = isset($this->data['dedupe_key']) && $this->data['dedupe_key'] !== ''
            ? (string) $this->data['dedupe_key']
            : null;
        $dedupeHours = isset($this->data['dedupe_hours']) ? max(0, (int) $this->data['dedupe_hours']) : 24;

        if ($this->persistInApp ?? false) {
            try {
                if ($this->topic !== null && $this->topic !== '') {
                    $inAppService->notifyAllUsers(
                        $this->title,
                        $this->body,
                        $this->data,
                        $category ?? 'BROADCAST',
                        $dedupeKey,
                        $dedupeHours
                    );
                } elseif ($this->businessId !== null && $this->businessId !== '') {
                    $inAppService->notifyBusiness(
                        $this->businessId,
                        $this->title,
                        $this->body,
                        $this->data,
                        $category,
                        $dedupeKey,
                        $dedupeHours
                    );
                } elseif ($this->userIds !== null && $this->userIds !== []) {
                    $inAppService->notifyUsers(
                        $this->userIds,
                        $this->title,
                        $this->body,
                        $this->data,
                        null,
                        $category,
                        $dedupeKey,
                        $dedupeHours
                    );
                }
            } catch (\Throwable $e) {
                Log::warning('In-app notification persistence failed: '.$e->getMessage(), [
                    'topic' => $this->topic,
                    'business_id' => $this->businessId,
                    'title' => $this->title,
                ]);
            }
        }

        try {
            if ($this->topic !== null && $this->topic !== '') {
                $fcmService->sendToTopic($this->topic, $this->title, $this->body, $this->data);

                return;
            }

            if ($this->businessId !== null && $this->businessId !== '') {
                $fcmService->sendToBusiness($this->businessId, $this->title, $this->body, $this->data);

                return;
            }

            if ($this->userIds !== null && $this->userIds !== []) {
                $fcmService->sendToUsers($this->userIds, $this->title, $this->body, $this->data);
            }
        } catch (\Throwable $e) {
            Log::error('FCM notification job failed: '.$e->getMessage(), [
                'topic' => $this->topic,
                'business_id' => $this->businessId,
                'user_count' => is_array($this->userIds) ? count($this->userIds) : 0,
                'title' => $this->title,
            ]);

            if ($this->rethrowOnFailure ?? false) {
                throw $e;
            }
        }
    }
}
