<?php

namespace App\Services;

use App\Contracts\TaxRates;

class FlatTaxRates implements TaxRates
{
    public function rate(string $country): int
    {
        return 20;
    }
}
