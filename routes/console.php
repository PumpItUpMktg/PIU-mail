<?php

use Illuminate\Support\Facades\Schedule;

// Re-import any county NJOGIS has republished since our last load.
Schedule::command('piu:check-nj-parcels-freshness')
    ->weeklyOn(1, '04:17')
    ->withoutOverlapping()
    ->onOneServer();

// Pennsylvania county layers publish no single "republished" date, and the
// counties update weekly to monthly: re-import every loaded PA county monthly.
Schedule::command('piu:import-pa-parcels --refresh')
    ->monthlyOn(2, '03:41')
    ->withoutOverlapping()
    ->onOneServer();

// Proves the scheduler is running (read by `php artisan piu:status`).
Schedule::command('piu:scheduler-heartbeat')->everyFifteenMinutes();

// Relay 04: hand mailings whose mail date has come to Lob (the Developer plan
// can't schedule on Lob's side). Hourly, so a mailing goes out early on its mail date.
Schedule::command('piu:dispatch-mailings')->hourly()->timezone(config('piu.timezone', 'America/New_York'));

// Relay 05: pull changed Joby jobs (seeds + postcard attribution).
Schedule::command('piu:sync-joby')->everyTenMinutes()->withoutOverlapping(30);
