<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Schedule warmup command every 5 minutes to prevent cold start
Schedule::command('app:warmup')->everyFiveMinutes();

// Process scheduled WA blasts every minute
Schedule::command('wa-blast:process-scheduled')->everyMinute();

// Prune expired Sanctum personal access tokens daily (DEC-02)
Schedule::command('sanctum:prune-expired --hours=24')->dailyAt('02:30');

