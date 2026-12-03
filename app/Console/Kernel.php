<?php

namespace App\Console;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Console\Kernel as ConsoleKernel;

class Kernel extends ConsoleKernel
{
    /**
     * The Artisan commands provided by your application.
     *
     * @var array
     */
    protected $commands = [
        //
    ];

    /**
     * Define the application's command schedule.
     *
     * @param  \Illuminate\Console\Scheduling\Schedule  $schedule
     * @return void
     */
    protected function schedule(Schedule $schedule)
    {
        $schedule->command('media:enforce-retention')->dailyAt('02:15')->withoutOverlapping();
        $schedule->command('crm:purge-import-files')->dailyAt('02:45')->withoutOverlapping();
        // Short mutex expiry: a hard-killed run must not block CRM sending for the default 24 hours.
        $schedule->command('crm:dispatch-campaigns')->everyMinute()->withoutOverlapping(10)->onOneServer();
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
