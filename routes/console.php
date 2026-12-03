<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Locks use the default cache store (file on a single server). Expiry is in minutes, so
// a crashed run never blocks the task for longer than that. Start/finish/failure and
// duration are logged to storage/logs/scheduler-*.log (see SchedulerLogSubscriber).
Schedule::command('crm:release-expired-holds')
    ->everyMinute()
    ->withoutOverlapping(10);

Schedule::command('billing:sync-subscriptions')
    ->dailyAt('00:10')
    ->withoutOverlapping(120);
