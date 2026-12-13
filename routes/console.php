<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('vendors:deactivate-expired')
    ->daily()
    ->timezone(config('app.timezone'));
Schedule::command('rental:send-payment-notifications')
    ->dailyAt('08:00')
    ->timezone(config('app.timezone'))
    ->withoutOverlapping(60);
Schedule::command('rental-summary:retry-notifications')
    ->hourly()
    ->timezone(config('app.timezone'))
    ->withoutOverlapping(30);
Schedule::command('rental:process-notification-outbox --limit=20')
    ->everyMinute()
    ->timezone(config('app.timezone'))
    ->withoutOverlapping(15)
    ->onOneServer();
