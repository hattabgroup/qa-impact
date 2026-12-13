<?php

namespace App\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Support\Facades\Log;

class ShipOrder implements ShouldQueue
{
    use Dispatchable;

    public function __construct(public int $order)
    {
    }

    public function handle(): void
    {
        Log::info('shipping order ' . $this->order);
    }
}
