<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('subscriptions:send-alerts')
    ->everySixHours()
    ->withoutOverlapping();

Schedule::command('subscriptions:reconcile-pending-payments')
    ->everyFiveMinutes()
    ->withoutOverlapping();

Schedule::command('emails:sync-imap')
    ->everyFifteenMinutes()
    ->withoutOverlapping(20);

Schedule::command('emails:process-retries')
    ->everyFifteenMinutes()
    ->withoutOverlapping(10);

Schedule::command('emails:prune-retention')
    ->dailyAt('03:15')
    ->withoutOverlapping(30);
