<?php

use App\Models\Order;
use Illuminate\Support\Facades\Route;

Route::post('/orders', function () {
    return Order::create(['number' => 'A-1', 'status' => 'open']);
});

Route::get('/orders/open', function () {
    return Order::open()->get();
});

Route::get('/orders/{id}', function (int $id) {
    return Order::find($id);
});
