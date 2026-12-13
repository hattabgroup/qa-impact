<?php

use App\Livewire\Counter;
use Illuminate\Support\Facades\Route;

Route::view('/', 'home');
Route::view('/shop', 'shop');
Route::view('/about', 'about');
Route::get('/counter', Counter::class);
