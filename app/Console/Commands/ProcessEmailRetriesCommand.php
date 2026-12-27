<?php

namespace App\Console\Commands;

use App\Jobs\RetryEmailMessageJob;
use App\Models\EmailMailbox;
use App\Models\EmailMessage;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;

class ProcessEmailRetriesCommand extends Command
{
    protected $signature = 'emails:process-retries {--limit=50 : Maximum retry jobs to dispatch per run}';

    protected $description = 'Dispatch controlled retries for eligible temporary non-OTP email failures';

    public function handle(): int
    {
        if (! (bool) config('mail.monitoring.enabled', false)) {
            $this->info('Email monitoring is disabled (EMAIL_MONITORING_ENABLED=false).');

            return Command::SUCCESS;
        }

        if (! Schema::hasTable('email_messages')) {
            return Command::SUCCESS;
        }

        // Safely recover interrupted SMTP_SUBMITTING records as AMBIGUOUS (never auto-resend)
        $recovered = app(\App\Services\Email\EmailManagerService::class)->recoverStaleSubmitting(180);
        if ($recovered > 0) {
            $this->warn("Recovered {$recovered} stale SMTP_SUBMITTING record(s) as AMBIGUOUS.");
        }

        if (! (bool) config('mail.monitoring.auto_retry_enabled', false)) {
            $this->info('Auto-retry is disabled (EMAIL_AUTO_RETRY_ENABLED=false).');

            return Command::SUCCESS;
        }

        $limit = max(1, min(200, (int) $this->option('limit')));
        $nowUtc = CarbonImmutable::now('UTC')->format('Y-m-d H:i:s');

        $due = EmailMessage::query()
            ->where('mailbox_key', '!=', EmailMailbox::KEY_NOREPLY)
            ->where('contains_sensitive_secret', false)
            ->where('is_retry_eligible', true)
            ->where('smtp_status', EmailMessage::SMTP_RETRY_SCHEDULED)
            ->whereColumn('attempt_count', '<', 'max_attempts')
            ->whereNotNull('next_retry_at')
            ->where('next_retry_at', '<=', $nowUtc)
            ->orderBy('next_retry_at')
            ->limit($limit)
            ->get();

        foreach ($due as $msg) {
            RetryEmailMessageJob::dispatch($msg->id, false)->afterCommit();
        }

        $this->info("Dispatched {$due->count()} eligible email retry job(s).");

        return Command::SUCCESS;
    }
}
