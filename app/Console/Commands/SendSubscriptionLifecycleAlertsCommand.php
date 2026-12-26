<?php

namespace App\Console\Commands;

use App\Services\Subscription\SubscriptionNotificationService;
use Illuminate\Console\Command;

class SendSubscriptionLifecycleAlertsCommand extends Command
{
    protected $signature = 'subscriptions:send-alerts';

    protected $description = 'Send subscription expiring/expired (In-App, FCM, Email) and usage-based upgrade alerts';

    public function handle(SubscriptionNotificationService $notifications): int
    {
        $summary = $notifications->dispatchScheduledAlerts();

        $this->info(sprintf(
            'Subscription alerts processed: expiring=%d, expired=%d, upgrade_recommended=%d',
            $summary['expiring_notified'],
            $summary['expired_notified'],
            $summary['upgrade_recommended']
        ));

        return Command::SUCCESS;
    }
}
