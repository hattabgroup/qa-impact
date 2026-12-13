<?php

namespace App\Contracts;

interface TaxRates
{
    public function rate(string $country): int;
}
