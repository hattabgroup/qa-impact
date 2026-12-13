<?php

namespace App\Services;

class Currency
{
    public function format(int $cents): string
    {
        return number_format($cents / 100, 2) . ' EUR';
    }
}
