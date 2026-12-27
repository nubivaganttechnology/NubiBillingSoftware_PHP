<?php

namespace App\Filament\Widgets;

use App\Models\EmailMessage;
use App\Models\User;
use Carbon\CarbonImmutable;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;
use Illuminate\Support\Facades\Schema;

class EmailDeliveryStatsWidget extends StatsOverviewWidget
{
    public static function canView(): bool
    {
        $user = auth()->user();

        return $user instanceof User && $user->isActive() && $user->isPlatformSuperUser();
    }

    protected function getStats(): array
    {
        if (! Schema::hasTable('email_messages')) {
            return [];
        }

        $since = CarbonImmutable::now('UTC')->subHours(24)->format('Y-m-d H:i:s');
        $base = EmailMessage::query()->where('created_at', '>=', $since);

        $smtpAccepted = (clone $base)->where('smtp_status', EmailMessage::SMTP_ACCEPTED)->count();
        $deliveredDsn = (clone $base)->where('overall_delivery_status', EmailMessage::DELIVERY_DELIVERED)->count();
        $bounced = (clone $base)->whereIn('overall_delivery_status', [
            EmailMessage::DELIVERY_HARD_BOUNCED,
            EmailMessage::DELIVERY_SOFT_BOUNCED,
            EmailMessage::DELIVERY_PARTIALLY_BOUNCED,
        ])->count();
        $submitFailures = (clone $base)->whereIn('smtp_status', [
            EmailMessage::SMTP_PERM_FAILED,
            EmailMessage::SMTP_AMBIGUOUS,
            EmailMessage::SMTP_DEAD_LETTER,
        ])->count();
        $archivePendingOrFailed = EmailMessage::query()->whereIn('archive_status', [
            EmailMessage::ARCHIVE_PENDING,
            EmailMessage::ARCHIVE_FAILED,
            EmailMessage::ARCHIVE_EXHAUSTED,
        ])->count();

        return [
            Stat::make('SMTP Accepted (24h)', $smtpAccepted)
                ->description('Accepted by relay (not yet DSN-confirmed)')
                ->color('info'),
            Stat::make('Confirmed Delivered (24h)', $deliveredDsn)
                ->description('Confirmed via DSN action=delivered')
                ->color('success'),
            Stat::make('Bounced (24h)', $bounced)
                ->description('Hard, soft, or partial bounces')
                ->color($bounced > 0 ? 'danger' : 'success'),
            Stat::make('Critical Failures (24h)', $submitFailures)
                ->description('Permanent, ambiguous, or dead-letter')
                ->color($submitFailures > 0 ? 'danger' : 'success'),
            Stat::make('Sent Archive Backlog', $archivePendingOrFailed)
                ->description('INFO/SUPPORT awaiting IMAP Sent sync')
                ->color($archivePendingOrFailed > 0 ? 'warning' : 'success'),
        ];
    }
}
