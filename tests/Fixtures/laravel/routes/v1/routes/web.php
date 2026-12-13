<?php

use App\Http\Controllers\InvoiceController;
use App\Http\Controllers\OrderController;
use App\Services\OrderList;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return 'home';
});

Route::prefix('shop')->name('shop.')->group(function () {
    Route::get('/orders', [OrderController::class, 'index'])->name('orders.index');
    Route::post('/orders', [OrderController::class, 'store'])->name('orders.store');
    Route::get('/orders/{order}', [OrderController::class, 'show'])->name('orders.show');
});

Route::resource('invoices', InvoiceController::class)->only(['index', 'show']);

Route::get('/count', function (OrderList $orders) {
    return count($orders->all());
});
