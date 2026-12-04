<?php

use App\Modules\Identity\Http\Controllers\LoginController;
use App\Modules\Identity\Http\Controllers\RegisterUserController;
use Illuminate\Support\Facades\Route;

Route::post('/api/register', RegisterUserController::class);
Route::post('/api/login', LoginController::class)->middleware('throttle:login');
