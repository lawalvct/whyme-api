<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Retention rules: expired OTP challenges, idempotency records, and uploads that
// were never attached to anything (OFF05). Each model's prunable() says which rows.
// Open payments are re-checked with the gateway (PAY07): the safety net for missed webhooks.
Schedule::command('whyme:payments-reconcile')->everyFiveMinutes()->onOneServer()->withoutOverlapping();
// Delivered orders whose buyer never answered go to the staff queue (DEC07). Flags only; releases nothing.
Schedule::command('whyme:orders-flag-silent')->hourly()->onOneServer()->withoutOverlapping();
Schedule::command('whyme:payouts-reconcile')->everyFiveMinutes()->onOneServer()->withoutOverlapping();
// Confirm-delivery, Pro-ending and featured-ending reminders; each one is sent once (NOT01, DEC07).
Schedule::command('whyme:notifications-remind')->hourly()->onOneServer()->withoutOverlapping();
Schedule::command('whyme:monetisation-expire')->everyFifteenMinutes()->onOneServer()->withoutOverlapping();

Schedule::command('model:prune')->dailyAt('03:15')->onOneServer()->withoutOverlapping();
