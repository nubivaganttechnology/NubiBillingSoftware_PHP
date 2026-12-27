<?php

namespace App\Jobs;

use App\Models\EmailMessage;
use App\Services\Email\EmailSentArchiveService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Independently archives an already-SMTP_ACCEPTED INFO/SUPPORT message to IMAP Sent.
 * NEVER triggers SMTP resends on failure.
 */
class ArchiveEmailToSentJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [60, 300, 900];

    public function __construct(
        public readonly string $emailMessageId,
    ) {}

    public function handle(EmailSentArchiveService $archiver): void
    {
        // Respect feature flags at execution time
        if (! (bool) config('mail.monitoring.enabled', false) || ! (bool) config('mail.monitoring.sent_archive_enabled', false)) {
            return;
        }

        $message = EmailMessage::query()->find($this->emailMessageId);
        if (! $message) {
            return;
        }

        $archiver->archiveMessage($message);
    }
}
