<?php

use App\Contracts\TaxRates;
use App\Facades\Money;
use Illuminate\Support\Facades\Route;

Route::get('/tax/{country}', function (string $country, TaxRates $rates) {
    return $rates->rate($country);
});

Route::get('/price', function () {
    return Money::format(1000);
});

Route::get('/rate', function () {
    return app(TaxRates::class)->rate('DE');
});

Route::get('/about', function () {
    return 'about';
});
