<?php

namespace App\Console\Commands;

use App\Services\InvoiceMailer;
use Illuminate\Console\Command;

class SendInvoices extends Command
{
    protected $signature = 'invoices:send {--dry-run}';

    public function handle(InvoiceMailer $mailer): int
    {
        return $mailer->sendDue() > 0 ? self::SUCCESS : self::FAILURE;
    }
}
