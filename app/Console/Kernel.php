<?php

namespace App\Console;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Console\Kernel as ConsoleKernel;

class Kernel extends ConsoleKernel
{
    /**
     * Define the application's command schedule.
     */
    protected function schedule(Schedule $schedule): void
    {
        // Generate tasks untuk besok setiap hari jam 23:00
        $schedule->command('tasks:generate --days=1')
            ->dailyAt('23:00')
            ->withoutOverlapping()
            ->onOneServer()
            ->runInBackground();

        // Generate tasks untuk 2 hari ke depan (backup) setiap hari jam 00:30
        $schedule->command('tasks:generate --days=2')
            ->dailyAt('00:30')
            ->withoutOverlapping()
            ->onOneServer()
            ->runInBackground();

        // Cleanup old tasks setiap minggu (Minggu jam 02:00)
        $schedule->command('tasks:cleanup --days=180')
            ->weekly()
            ->sundays()
            ->at('02:00')
            ->withoutOverlapping()
            ->onOneServer();

        // Clear expired cache entries setiap jam
        $schedule->command('cache:prune-stale-tags')
            ->hourly()
            ->runInBackground();

        // Queue monitoring - restart if needed
        $schedule->command('queue:restart')
            ->everyFiveMinutes()
            ->when(function () {
                // Only restart if queue is stuck
                return cache()->get('queue:should_restart', false);
            });
    }

    /**
     * Register the commands for the application.
     */
    protected function commands(): void
    {
        $this->load(__DIR__ . '/Commands');

        require base_path('routes/console.php');
    }
}
