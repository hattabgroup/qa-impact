<?php

namespace App\Console;

use App\Jobs\ChaseInvoices;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Console\Kernel as ConsoleKernel;

class Kernel extends ConsoleKernel
{
    protected function schedule(Schedule $schedule): void
    {
        $schedule->command('invoices:send')->dailyAt('07:00');
        $schedule->job(new ChaseInvoices())->weekly();
        $schedule->command('logs:prune')->daily();
    }

    protected function commands(): void
    {
        $this->load(__DIR__.'/Commands');
    }
}
