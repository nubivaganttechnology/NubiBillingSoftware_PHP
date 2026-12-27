<?php

namespace App\Console\Commands;

use App\Services\Email\EmailPolicyService;
use App\Services\Email\ImapSyncService;
use Illuminate\Console\Command;

class SyncEmailImapCommand extends Command
{
    protected $signature = 'emails:sync-imap
        {--mailbox= : Specific mailbox key (info, support, noreply)}
        {--mode=all : Sync mode: all, bounces, or sent}
        {--max-seconds=45 : Soft wall-clock budget across mailboxes per run}';

    protected $description = 'Synchronize IMAP bounces (UID/UIDVALIDITY) and pending Sent-folder archives';

    public function handle(ImapSyncService $sync): int
    {
        if (! (bool) config('mail.monitoring.enabled', false)) {
            $this->info('Email monitoring is disabled (EMAIL_MONITORING_ENABLED=false).');

            return Command::SUCCESS;
        }

        $requestedMailbox = strtolower(trim((string) ($this->option('mailbox') ?? '')));
        $mode = strtolower(trim((string) ($this->option('mode') ?? 'all')));
        $maxSeconds = max(10, (int) $this->option('max-seconds'));
        $startedAt = microtime(true);

        if (! in_array($mode, ['all', 'bounces', 'sent'], true)) {
            $this->error("Invalid --mode value [{$mode}]. Allowed: all, bounces, sent.");

            return Command::INVALID;
        }

        $mailboxes = $requestedMailbox !== ''
            ? [$requestedMailbox]
            : EmailPolicyService::VALID_MAILBOXES;

        $hasErrors = false;
        foreach ($mailboxes as $mailboxKey) {
            if ((microtime(true) - $startedAt) >= $maxSeconds) {
                $this->warn("Time budget ({$maxSeconds}s) reached; deferring remaining mailboxes to next 15-minute run.");
                break;
            }

            if (! in_array($mailboxKey, EmailPolicyService::VALID_MAILBOXES, true)) {
                $this->error("Unknown mailbox [{$mailboxKey}].");
                $hasErrors = true;

                continue;
            }

            $stats = $sync->syncMailbox($mailboxKey, $mode);
            $this->info(sprintf(
                '[%s] scanned=%d dsns=%d matched=%d unmatched=%d archived=%d archive_failed=%d errors=%d',
                $mailboxKey,
                $stats['scanned'],
                $stats['dsns'],
                $stats['matched'],
                $stats['unmatched'],
                $stats['archived'],
                $stats['archive_failed'],
                count($stats['errors'])
            ));

            if ($stats['errors'] !== []) {
                $hasErrors = true;
                foreach ($stats['errors'] as $err) {
                    $this->warn("  -> {$err}");
                }
            }
        }

        return $hasErrors ? Command::FAILURE : Command::SUCCESS;
    }
}
