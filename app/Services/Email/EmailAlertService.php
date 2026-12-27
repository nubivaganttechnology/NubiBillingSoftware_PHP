<?php

namespace App\Services\Email;

use App\Jobs\SendFcmNotificationJob;
use App\Models\EmailDeliveryEvent;
use App\Models\EmailMessage;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Dispatches deduped, rate-limited critical email failure alerts via FCM + in-app notifications
 * strictly to active platform SuperUsers (SUPER_ADMIN, SUPER_USER, DEVELOPER).
 */
class EmailAlertService
{
    /**
     * Resolve active platform SuperUser IDs matching User::isPlatformSuperUser().
     *
     * @return list<string>
     */
    public function resolveAuthorizedAdminIds(): array
    {
        if (! Schema::hasTable('users')) {
            return [];
        }

        return User::query()
            ->whereRaw('UPPER(status) = ?', ['ACTIVE'])
            ->whereRaw('UPPER(role) IN (?, ?, ?)', ['SUPER_ADMIN', 'SUPER_USER', 'DEVELOPER'])
            ->where('is_deleted', false)
            ->pluck('id')
            ->map(static fn ($id): string => (string) $id)
            ->filter(static fn (string $id): bool => $id !== '')
            ->unique()
            ->values()
            ->all();
    }

    public function alertSmtpCriticalFailure(EmailMessage $message, string $outcome, ?string $summary): void
    {
        $bucket = gmdate('YmdH');
        $dedupeKey = "email_alert:smtp:{$message->mailbox_key}:{$outcome}:{$bucket}";
        $title = "Email Alert: {$outcome} ({$message->mailbox_key})";
        $body = sprintf(
            'Critical %s email failure on [%s] (%s). %s',
            $message->category,
            $message->mailbox_key,
            $message->tracking_id,
            EmailSanitizer::sanitizeErrorSummary($summary, (bool) $message->contains_sensitive_secret, 160) ?? 'Inspect Email Management dashboard.'
        );

        $this->dispatchAlert($dedupeKey, $title, $body, [
            'category' => 'EMAIL_MONITORING',
            'type' => 'email_critical_failure',
            'mailbox_key' => $message->mailbox_key,
            'email_message_id' => $message->id,
            'tracking_id' => $message->tracking_id,
            'email_category' => $message->category,
            'outcome' => $outcome,
            'target_screen' => 'admin_email_monitoring',
        ]);
    }

    public function alertArchiveExhausted(EmailMessage $message): void
    {
        $dedupeKey = "email_alert:archive_exhausted:{$message->mailbox_key}:{$message->id}";
        $title = "Sent Archive Exhausted ({$message->mailbox_key})";
        $body = sprintf(
            'Email %s was SMTP_ACCEPTED but Sent archiving failed after %d attempts. Email was NOT resent.',
            $message->tracking_id,
            $message->archive_attempt_count
        );

        $this->dispatchAlert($dedupeKey, $title, $body, [
            'category' => 'EMAIL_MONITORING',
            'type' => 'email_archive_exhausted',
            'mailbox_key' => $message->mailbox_key,
            'email_message_id' => $message->id,
            'tracking_id' => $message->tracking_id,
            'target_screen' => 'admin_email_monitoring',
        ]);
    }

    public function alertImapSyncFailure(string $mailboxKey, int $consecutiveFailures, ?string $error): void
    {
        $threshold = max(1, (int) config('mail.monitoring.alerts.imap_failure_threshold', 3));
        if ($consecutiveFailures < $threshold) {
            return;
        }

        $bucket = gmdate('YmdH');
        $dedupeKey = "email_alert:imap_sync:{$mailboxKey}:{$bucket}";
        $title = "IMAP Sync Unhealthy ({$mailboxKey})";
        $body = sprintf(
            'Mailbox [%s] failed IMAP sync %d consecutive times. %s',
            $mailboxKey,
            $consecutiveFailures,
            EmailSanitizer::sanitizeErrorSummary($error, true, 160) ?? 'Check IMAP connectivity and credentials.'
        );

        $this->dispatchAlert($dedupeKey, $title, $body, [
            'category' => 'EMAIL_MONITORING',
            'type' => 'email_imap_unhealthy',
            'mailbox_key' => $mailboxKey,
            'consecutive_failures' => (string) $consecutiveFailures,
            'target_screen' => 'admin_email_monitoring',
        ]);
    }

    public function checkAndAlertHardBounceSpike(string $mailboxKey): void
    {
        if (! Schema::hasTable('email_delivery_events')) {
            return;
        }

        $threshold = max(1, (int) config('mail.monitoring.alerts.hard_bounce_spike_threshold', 3));
        $windowMinutes = max(5, (int) config('mail.monitoring.alerts.hard_bounce_window_minutes', 60));
        $since = now('UTC')->subMinutes($windowMinutes);

        $recentCount = EmailDeliveryEvent::query()
            ->where('mailbox_key', $mailboxKey)
            ->where('event_type', 'BOUNCE_HARD')
            ->where('occurred_at', '>=', $since->format('Y-m-d H:i:s'))
            ->count();

        if ($recentCount < $threshold) {
            return;
        }

        $bucket = gmdate('YmdH');
        $dedupeKey = "email_alert:bounce_spike:{$mailboxKey}:{$bucket}";
        $title = "Hard Bounce Spike ({$mailboxKey})";
        $body = sprintf(
            'Mailbox [%s] recorded %d hard bounces in the last %d minutes.',
            $mailboxKey,
            $recentCount,
            $windowMinutes
        );

        $this->dispatchAlert($dedupeKey, $title, $body, [
            'category' => 'EMAIL_MONITORING',
            'type' => 'email_hard_bounce_spike',
            'mailbox_key' => $mailboxKey,
            'bounce_count' => (string) $recentCount,
            'window_minutes' => (string) $windowMinutes,
            'target_screen' => 'admin_email_monitoring',
        ]);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function dispatchAlert(string $dedupeKey, string $title, string $body, array $data): void
    {
        if (! (bool) config('mail.monitoring.fcm_alerts_enabled', false)) {
            return;
        }

        $dedupeMinutes = max(5, (int) config('mail.monitoring.alerts.dedupe_minutes', 60));
        if (! Cache::add("email_alert_lock:{$dedupeKey}", true, now()->addMinutes($dedupeMinutes))) {
            return;
        }

        try {
            $adminIds = $this->resolveAuthorizedAdminIds();
            if ($adminIds === []) {
                return;
            }

            $data['dedupe_key'] = $dedupeKey;
            $data['dedupe_hours'] = (string) max(1, (int) ceil($dedupeMinutes / 60));

            SendFcmNotificationJob::dispatch(
                $adminIds,
                null,
                $title,
                $body,
                $data,
                null,
                true,
                true
            )->afterCommit();
        } catch (\Throwable $e) {
            Log::warning('Failed dispatching critical email FCM alert: '.EmailSanitizer::sanitizeErrorSummary($e->getMessage(), true));
        }
    }
}
