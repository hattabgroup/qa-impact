<?php

use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return 'home';
});

Route::get('/admin', function () {
    return 'admin';
})->middleware('admin');
