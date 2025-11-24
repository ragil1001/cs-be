<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Generate tasks untuk besok setiap hari jam 23:00
Schedule::command('tasks:generate --days=1')
    ->dailyAt('23:00')
    ->withoutOverlapping()
    ->onOneServer()
    ->runInBackground();

// Generate tasks untuk 2 hari ke depan (backup) setiap hari jam 00:30
Schedule::command('tasks:generate --days=2')
    ->dailyAt('00:30')
    ->withoutOverlapping()
    ->onOneServer()
    ->runInBackground();

// Cleanup old tasks setiap minggu (Minggu jam 02:00)
Schedule::command('tasks:cleanup --days=180')
    ->weekly()
    ->sundays()
    ->at('02:00')
    ->withoutOverlapping()
    ->onOneServer();

// Clear expired cache entries setiap jam
Schedule::command('cache:prune-stale-tags')
    ->hourly()
    ->runInBackground();

// Queue monitoring - restart if needed
Schedule::command('queue:restart')
    ->everyFiveMinutes()
    ->when(function () {
        // Only restart if queue is stuck
        return cache()->get('queue:should_restart', false);
    });
