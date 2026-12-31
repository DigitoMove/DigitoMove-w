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
        $schedule->command('invoices:reconcile')->everyFiveMinutes()->withoutOverlapping();
        if (config('deployments.enabled')) {
            $schedule->command('deployments:scan')->everyMinute()
                ->withoutOverlapping(5)->runInBackground();
            if (config('deployments.execution_enabled')) {
                $schedule->command('deployments:work')->everyMinute()->withoutOverlapping(65)->runInBackground();
            }
        }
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
