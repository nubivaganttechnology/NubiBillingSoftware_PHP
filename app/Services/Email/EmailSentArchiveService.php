<?php

namespace App\Services\Email;

use App\Models\EmailDeliveryEvent;
use App\Models\EmailMailbox;
use App\Models\EmailMessage;
use App\Services\Email\Contracts\ImapClientInterface;
use App\Services\Email\Imap\ImapOperationException;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Independently archives encrypted raw MIME copies of INFO and SUPPORT emails to IMAP Sent.
 * NEVER modifies smtp_status and NEVER resends an email over SMTP on archive failure.
 */
class EmailSentArchiveService
{
    public function __construct(
        private readonly EmailPolicyService $policy,
        private readonly ImapClientInterface $imap,
        private readonly EmailAlertService $alerts,
    ) {}

    public function archiveMessage(EmailMessage $message): bool
    {
        if ($message->contains_sensitive_secret || $message->mailbox_key === EmailMailbox::KEY_NOREPLY) {
            $message->forceFill(['archive_status' => EmailMessage::ARCHIVE_NOT_APPLICABLE])->save();

            return false;
        }

        if ($message->archive_status === EmailMessage::ARCHIVE_ARCHIVED) {
            return true;
        }

        // Never automatically repeat an APPEND with an uncertain outcome
        if (in_array($message->archive_status, [EmailMessage::ARCHIVE_AMBIGUOUS, EmailMessage::ARCHIVE_EXHAUSTED], true)) {
            return false;
        }

        if ($message->smtp_status !== EmailMessage::SMTP_ACCEPTED) {
            return false;
        }

        if (! $this->policy->isMonitoringEnabled() || ! $this->policy->shouldArchiveSent($message->mailbox_key, false)) {
            return false;
        }

        $maxAttempts = max(1, (int) config('mail.monitoring.retry.archive_max_attempts', 5));
        if ($message->archive_attempt_count >= $maxAttempts) {
            $this->markExhausted($message, 'Maximum archive attempts reached.');

            return false;
        }

        if (! $this->policy->hasImapCredentials($message->mailbox_key)) {
            $this->recordArchiveFailure($message, 'IMAP credentials are not configured for this mailbox.');

            return false;
        }

        $lock = Cache::lock("email_archive:{$message->id}", 120);
        if (! $lock->get()) {
            return false;
        }

        $spoolPath = '';
        $disk = (string) config('mail.monitoring.spool_disk', 'private');
        $policy = $this->policy->policyFor($message->mailbox_key);
        $appendResult = null;
        $appendException = null;

        try {
            // Atomic DB claim enforcing policy, status, and max_attempts limits
            $claimed = EmailMessage::query()
                ->where('id', $message->id)
                ->where('contains_sensitive_secret', false)
                ->where('mailbox_key', '!=', EmailMailbox::KEY_NOREPLY)
                ->where('smtp_status', EmailMessage::SMTP_ACCEPTED)
                ->whereIn('archive_status', [EmailMessage::ARCHIVE_PENDING, EmailMessage::ARCHIVE_FAILED])
                ->where('archive_attempt_count', '<', $maxAttempts)
                ->update([
                    'archive_status' => EmailMessage::ARCHIVE_ARCHIVING,
                    'archive_attempt_count' => DB::raw('archive_attempt_count + 1'),
                    'updated_at' => CarbonImmutable::now('UTC')->format('Y-m-d H:i:s'),
                ]);

            if ($claimed !== 1) {
                return false;
            }

            $message->refresh();
            $spoolPath = (string) ($message->archive_spool_path ?? '');
            if ($spoolPath === '' || ! Storage::disk($disk)->exists($spoolPath)) {
                $this->recordArchiveFailure($message, 'Encrypted archive spool file is missing or expired.');

                return false;
            }

            $encrypted = Storage::disk($disk)->get($spoolPath);
            $rawMime = Crypt::decryptString($encrypted);

            // Phase 1: IMAP transport execution ONLY (separated from post-APPEND DB/storage/event operations)
            try {
                $this->imap->connect(
                    host: (string) $policy['imap_host'],
                    port: $policy['imap_port'],
                    encryption: $policy['imap_encryption'],
                    username: (string) $policy['imap_username'],
                    password: (string) $policy['imap_password'],
                );
                $appendResult = $this->imap->appendRawMessage($policy['sent_folder'], $rawMime, ['\\Seen']);
            } catch (Throwable $e) {
                $appendException = $e;
            } finally {
                $this->imap->close();
            }

            if ($appendException !== null) {
                if ($appendException instanceof ImapOperationException && $appendException->isAmbiguous) {
                    $this->markAmbiguous($message, 'IMAP APPEND outcome ambiguous after transfer started; marked ARCHIVE_AMBIGUOUS to prevent duplicate Sent copy.');
                } else {
                    $sanitized = EmailSanitizer::sanitizeErrorSummary($appendException->getMessage(), true) ?? 'IMAP Sent archive failed.';
                    $this->recordArchiveFailure($message, $sanitized);
                }

                return false;
            }

            // Phase 2: Post-APPEND persistence (NEVER flips confirmed APPEND back to FAILED or repeats APPEND!)
            try {
                Storage::disk($disk)->delete($spoolPath);
            } catch (Throwable $storageErr) {
                Log::warning('Post-APPEND spool deletion failed', [
                    'tracking_id' => $message->tracking_id,
                    'exception_class' => $storageErr::class,
                ]);
            }

            try {
                $nowUtc = CarbonImmutable::now('UTC');
                // Conditional update: never overwrite a newer terminal archive state
                $updated = EmailMessage::query()
                    ->where('id', $message->id)
                    ->whereNotIn('archive_status', [EmailMessage::ARCHIVE_ARCHIVED, EmailMessage::ARCHIVE_AMBIGUOUS, EmailMessage::ARCHIVE_EXHAUSTED])
                    ->update([
                        'archive_status' => EmailMessage::ARCHIVE_ARCHIVED,
                        'archive_spool_path' => null,
                        'archived_at' => $nowUtc->format('Y-m-d H:i:s'),
                        'archived_imap_uid' => $appendResult['uid'] ?? null,
                        'archived_uid_validity' => $appendResult['uid_validity'] ?? null,
                        'archive_next_retry_at' => null,
                        'archive_last_error' => null,
                        'last_event_at' => $nowUtc->format('Y-m-d H:i:s'),
                        'updated_at' => $nowUtc->format('Y-m-d H:i:s'),
                    ]);

                if ($updated === 1) {
                    $this->appendEvent($message, 'ARCHIVE_SYNCED', 'Message archived to IMAP Sent folder.', [
                        'folder' => $policy['sent_folder'],
                        'uid' => $appendResult['uid'] ?? null,
                        'uid_validity' => $appendResult['uid_validity'] ?? null,
                    ]);
                }
            } catch (Throwable $postErr) {
                Log::error('Post-APPEND database/event persistence failed (APPEND already succeeded; NOT repeating)', [
                    'tracking_id' => $message->tracking_id,
                    'mailbox' => $message->mailbox_key,
                    'exception_class' => $postErr::class,
                ]);
            }

            return true;
        } finally {
            $lock->release();
        }
    }

    /**
     * Safely recover stale ARCHIVE_ARCHIVING records as ARCHIVE_AMBIGUOUS (never auto-repeats APPEND).
     */
    public function recoverStaleArchiving(int $olderThanSeconds = 180): int
    {
        $cutoff = CarbonImmutable::now('UTC')->subSeconds(max(60, $olderThanSeconds))->format('Y-m-d H:i:s');
        $nowUtc = CarbonImmutable::now('UTC')->format('Y-m-d H:i:s');

        $stale = EmailMessage::query()
            ->where('archive_status', EmailMessage::ARCHIVE_ARCHIVING)
            ->where('updated_at', '<=', $cutoff)
            ->get();

        $recovered = 0;
        foreach ($stale as $msg) {
            $updated = EmailMessage::query()
                ->where('id', $msg->id)
                ->where('archive_status', EmailMessage::ARCHIVE_ARCHIVING)
                ->update([
                    'archive_status' => EmailMessage::ARCHIVE_AMBIGUOUS,
                    'archive_next_retry_at' => null,
                    'archive_last_error' => 'Archive interrupted before outcome confirmation; marked ARCHIVE_AMBIGUOUS (never auto-repeated).',
                    'last_event_at' => $nowUtc,
                    'updated_at' => $nowUtc,
                ]);

            if ($updated === 1) {
                $recovered++;
                $this->appendEvent($msg, 'ARCHIVE_AMBIGUOUS', 'Recovered stale ARCHIVE_ARCHIVING record as ARCHIVE_AMBIGUOUS.');
            }
        }

        return $recovered;
    }

    private function markAmbiguous(EmailMessage $message, string $reason): void
    {
        $nowUtc = CarbonImmutable::now('UTC');
        $updated = EmailMessage::query()
            ->where('id', $message->id)
            ->whereNotIn('archive_status', [EmailMessage::ARCHIVE_ARCHIVED, EmailMessage::ARCHIVE_AMBIGUOUS, EmailMessage::ARCHIVE_EXHAUSTED])
            ->update([
                'archive_status' => EmailMessage::ARCHIVE_AMBIGUOUS,
                'archive_next_retry_at' => null,
                'archive_last_error' => $reason,
                'last_event_at' => $nowUtc->format('Y-m-d H:i:s'),
                'updated_at' => $nowUtc->format('Y-m-d H:i:s'),
            ]);

        if ($updated === 1) {
            $this->appendEvent($message, 'ARCHIVE_AMBIGUOUS', $reason);
        }
    }

    private function markExhausted(EmailMessage $message, string $reason): void
    {
        $nowUtc = CarbonImmutable::now('UTC');
        $updated = EmailMessage::query()
            ->where('id', $message->id)
            ->whereNotIn('archive_status', [EmailMessage::ARCHIVE_ARCHIVED, EmailMessage::ARCHIVE_AMBIGUOUS, EmailMessage::ARCHIVE_EXHAUSTED])
            ->update([
                'archive_status' => EmailMessage::ARCHIVE_EXHAUSTED,
                'archive_next_retry_at' => null,
                'archive_last_error' => $reason,
                'last_event_at' => $nowUtc->format('Y-m-d H:i:s'),
                'updated_at' => $nowUtc->format('Y-m-d H:i:s'),
            ]);

        if ($updated === 1) {
            $this->appendEvent($message, 'ARCHIVE_EXHAUSTED', $reason);
            $this->alerts->alertArchiveExhausted($message);
        }
    }

    private function recordArchiveFailure(EmailMessage $message, string $error): void
    {
        $maxAttempts = max(1, (int) config('mail.monitoring.retry.archive_max_attempts', 5));
        $backoff = (array) config('mail.monitoring.retry.archive_backoff_minutes', [5, 15, 30, 60, 180]);
        $attempts = $message->archive_attempt_count;
        $nowUtc = CarbonImmutable::now('UTC');

        $exhausted = $attempts >= $maxAttempts;
        $nextRetryAt = null;
        if (! $exhausted) {
            $idx = max(0, min(count($backoff) - 1, max(0, $attempts - 1)));
            $nextRetryAt = $nowUtc->addMinutes((int) $backoff[$idx]);
        }

        // Conditional update: stale attempt must NEVER overwrite a newer terminal state
        $updated = EmailMessage::query()
            ->where('id', $message->id)
            ->whereNotIn('archive_status', [EmailMessage::ARCHIVE_ARCHIVED, EmailMessage::ARCHIVE_AMBIGUOUS, EmailMessage::ARCHIVE_EXHAUSTED])
            ->update([
                'archive_status' => $exhausted ? EmailMessage::ARCHIVE_EXHAUSTED : EmailMessage::ARCHIVE_FAILED,
                'archive_next_retry_at' => $nextRetryAt?->format('Y-m-d H:i:s'),
                'archive_last_error' => $error,
                'last_event_at' => $nowUtc->format('Y-m-d H:i:s'),
                'updated_at' => $nowUtc->format('Y-m-d H:i:s'),
            ]);

        if ($updated !== 1) {
            return;
        }

        $this->appendEvent($message, $exhausted ? 'ARCHIVE_EXHAUSTED' : 'ARCHIVE_FAILED', $error, [
            'attempt' => $attempts,
            'next_retry_at' => $nextRetryAt?->toIso8601String(),
        ]);

        if ($exhausted) {
            $this->alerts->alertArchiveExhausted($message);
        }
    }

    /**
     * @param  array<string, mixed>  $metadata
     */
    private function appendEvent(EmailMessage $message, string $eventType, string $summary, array $metadata = []): void
    {
        $nowUtc = CarbonImmutable::now('UTC');
        EmailDeliveryEvent::query()->create([
            'email_message_id' => $message->id,
            'mailbox_key' => $message->mailbox_key,
            'source' => EmailDeliveryEvent::SOURCE_IMAP_ARCHIVE,
            'event_type' => $eventType,
            'summary' => $summary,
            'metadata' => EmailSanitizer::sanitizeMetadata($metadata, true),
            'idempotency_hash' => hash('sha256', "arch|{$message->id}|{$eventType}|{$message->archive_attempt_count}|{$nowUtc->format('YmdHisu')}"),
            'occurred_at' => $nowUtc,
            'created_at' => $nowUtc,
        ]);
    }
}
