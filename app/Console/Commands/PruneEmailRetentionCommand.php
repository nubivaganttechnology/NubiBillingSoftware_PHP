<?php

namespace App\Console\Commands;

use App\Services\Email\EmailRetentionService;
use Illuminate\Console\Command;

class PruneEmailRetentionCommand extends Command
{
    protected $signature = 'emails:prune-retention {--dry-run : Report rows/files that would be removed without deleting}';

    protected $description = 'Prune expired email spool files, delivery events, UID cursors, and aged message metadata';

    public function handle(EmailRetentionService $retention): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $summary = $retention->prune($dryRun);

        $prefix = $dryRun ? '[DRY-RUN] ' : '';
        $this->info(sprintf(
            '%sEmail retention complete: spool_deleted=%d events_deleted=%d cursors_deleted=%d messages_deleted=%d',
            $prefix,
            $summary['spool_deleted'],
            $summary['events_deleted'],
            $summary['cursors_deleted'],
            $summary['messages_deleted']
        ));

        return Command::SUCCESS;
    }
}
