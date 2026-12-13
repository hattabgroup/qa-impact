<?php

namespace App\Providers;

use App\Contracts\TaxRates;
use App\Services\Currency;
use App\Services\FlatTaxRates;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(TaxRates::class, FlatTaxRates::class);
        $this->app->singleton(Currency::class);
    }
}
