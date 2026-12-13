<?php

namespace App\Listeners;

use App\Events\OrderPlaced;
use Illuminate\Support\Facades\Log;

class SendReceipt
{
    public function handle(OrderPlaced $event): void
    {
        Log::info('receipt for ' . $event->order);
    }
}
