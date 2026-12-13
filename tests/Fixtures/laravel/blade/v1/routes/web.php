<?php

use App\Http\Controllers\ProfileController;
use Illuminate\Support\Facades\Route;

Route::view('/dashboard', 'dashboard');
Route::get('/profile', [ProfileController::class, 'show']);
Route::view('/plain', 'plain');
