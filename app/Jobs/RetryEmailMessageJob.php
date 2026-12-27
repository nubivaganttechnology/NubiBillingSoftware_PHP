<?php

namespace App\Jobs;

use App\Models\EmailMailbox;
use App\Models\EmailMessage;
use App\Services\Email\EmailManagerService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;

/**
 * Executes controlled retries for eligible temporary failures on non-OTP mailboxes.
 */
class RetryEmailMessageJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public function __construct(
        public readonly string $emailMessageId,
        public readonly bool $isManual = false,
    ) {}

    public function handle(EmailManagerService $manager): void
    {
        // Respect feature flags at execution time (handles kill-switch flipped while job was queued)
        if (! (bool) config('mail.monitoring.enabled', false)) {
            return;
        }

        if (! $this->isManual && ! (bool) config('mail.monitoring.auto_retry_enabled', false)) {
            return;
        }

        $lock = Cache::lock("email_retry:{$this->emailMessageId}", 120);
        if (! $lock->get()) {
            return;
        }

        try {
            $message = EmailMessage::query()->find($this->emailMessageId);
            if (! $message) {
                return;
            }

            if ($message->contains_sensitive_secret || $message->mailbox_key === EmailMailbox::KEY_NOREPLY) {
                return;
            }

            $manager->retryMessage($message, $this->isManual);
        } finally {
            $lock->release();
        }
    }
}
