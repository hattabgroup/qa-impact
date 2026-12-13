<?php

use App\Jobs\ChaseInvoices;
use Illuminate\Support\Facades\Schedule;

Schedule::command('invoices:send')->dailyAt('07:00');
Schedule::job(new ChaseInvoices())->weekly();
Schedule::command('logs:prune')->daily();
