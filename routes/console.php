<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Runs on its own schedule so a payment problem never delays the Outlook sync, and vice versa.
$paymentInterval = max(1, (int) config('services.converge.payment_sync_interval_minutes', 15));

Schedule::command('payments:sync-converge')
    ->cron('*/'.$paymentInterval.' * * * *')
    ->withoutOverlapping()
    ->when(fn () => (bool) config('services.converge.payment_sync_enabled'));

$outlookInterval = max(1, (int) config('services.outlook.sync_interval_minutes', 15));

Schedule::command('outlook:sync-consultations')
    ->cron('*/'.$outlookInterval.' * * * *')
    ->withoutOverlapping()
    ->when(fn () => (bool) config('services.outlook.enabled'));

// Processes queued work, such as cancellation emails and Outlook removal, without a
// separate always-running queue worker. Stops when the queue is empty.
Schedule::command('queue:work --stop-when-empty --max-time=50 --tries=1 --timeout=120')
    ->everyMinute()
    ->withoutOverlapping();

Schedule::command('consultations:send-reminders')
    ->dailyAt('08:00')
    ->withoutOverlapping();
