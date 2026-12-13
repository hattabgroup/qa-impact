<?php

use App\Events\OrderPlaced;
use Illuminate\Support\Facades\Route;

Route::post('/orders', function () {
    OrderPlaced::dispatch(1);
});

Route::post('/orders/import', function () {
    event(new OrderPlaced(2));
});

Route::get('/orders', function () {
    return [];
});
