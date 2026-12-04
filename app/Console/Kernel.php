<?php

namespace App\Console;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Console\Kernel as ConsoleKernel;

class Kernel extends ConsoleKernel
{
    /**
     * Define the application's command schedule.
     *
     * @param  \Illuminate\Console\Scheduling\Schedule  $schedule
     * @return void
     */
    protected function schedule(Schedule $schedule)
    {
        // $schedule->command('inspire')->hourly();

        // Promasys due-soon / overdue card reminders (config per project in
        // Project settings -> Due reminders). Runs hourly; sends at most once
        // per recipient per day (or once total when repeat is disabled).
        $schedule->command('promasys:due-reminders')
            ->hourly()
            ->withoutOverlapping();

        // Safety net for tickets whose AMS approval completed but the onDone
        // callback was lost (multi-node/network). Reads AMS as source of truth
        // and moves waiting_approval tickets to open/rejected.
        $schedule->command('ticketing:reconcile-approvals')
            ->everyFiveMinutes()
            ->withoutOverlapping();
    }

    /**
     * Register the commands for the application.
     *
     * @return void
     */
    protected function commands()
    {
        $this->load(__DIR__.'/Commands');

        require base_path('routes/console.php');
    }
}
