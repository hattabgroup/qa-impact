<?php

use App\Jobs\SendNewsletter;
use App\Jobs\ShipOrder;
use Illuminate\Support\Facades\Route;

Route::post('/orders/{order}/ship', function (int $order) {
    ShipOrder::dispatch($order);
});

Route::post('/orders/{order}/reship', function (int $order) {
    dispatch(new ShipOrder($order));
});

Route::post('/newsletter', function () {
    dispatch(new SendNewsletter());
});
