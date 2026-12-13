<?php

namespace App\Listeners;

use App\Events\OrderPlaced;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Facades\Log;

class UpdateStock implements ShouldQueue
{
    public function handle(OrderPlaced $event): void
    {
        Log::info('stock for ' . $event->order);
    }
}
