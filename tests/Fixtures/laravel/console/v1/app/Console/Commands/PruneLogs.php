<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;

class PruneLogs extends Command
{
    protected $signature = 'logs:prune';

    public function handle(): void
    {
        $this->info('pruned');
    }
}
