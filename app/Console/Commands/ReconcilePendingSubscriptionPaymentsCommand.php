<?php

namespace App\Console\Commands;

use App\Services\Subscription\Gateway\SubscriptionGatewayOrchestrator;
use Illuminate\Console\Command;

class ReconcilePendingSubscriptionPaymentsCommand extends Command
{
    protected $signature = 'subscriptions:reconcile-pending-payments
        {--min-age=60 : Minimum age in seconds before reconciling an initiated payment}
        {--limit=50 : Maximum number of pending payments to check per run}';

    protected $description = 'Reconcile stale initiated online subscription payments against payment gateways';

    public function handle(SubscriptionGatewayOrchestrator $orchestrator): int
    {
        $minAge = max(0, (int) $this->option('min-age'));
        $limit = max(1, (int) $this->option('limit'));

        $summary = $orchestrator->reconcilePendingPayments(
            olderThanSeconds: $minAge,
            limit: $limit,
        );

        $this->info(sprintf(
            'Pending payment reconciliation: scanned=%d, verified=%d, failed=%d, pending=%d, errors=%d',
            $summary['scanned'],
            $summary['verified'],
            $summary['failed'],
            $summary['pending'],
            $summary['errors'],
        ));

        return Command::SUCCESS;
    }
}
