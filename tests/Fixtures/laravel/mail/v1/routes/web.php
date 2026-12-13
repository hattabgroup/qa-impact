<?php

use App\Mail\OrderShipped;
use App\Notifications\InvoicePaid;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Route;

Route::post('/orders/{order}/shipped', function () {
    Mail::to('customer@example.com')->send(new OrderShipped());
});

Route::post('/invoices/{invoice}/paid', function () {
    Notification::route('mail', 'customer@example.com')->notify(new InvoicePaid());
});

Route::get('/invoices', function () {
    return [];
});
