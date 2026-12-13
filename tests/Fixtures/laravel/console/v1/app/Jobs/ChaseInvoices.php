<?php

namespace App\Jobs;

use App\Services\InvoiceMailer;
use Illuminate\Contracts\Queue\ShouldQueue;

class ChaseInvoices implements ShouldQueue
{
    public function handle(InvoiceMailer $mailer): void
    {
        $mailer->sendDue();
    }
}
