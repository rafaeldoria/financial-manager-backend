<?php

use App\Modules\Identity\Http\Controllers\ForgotPasswordController;
use App\Modules\Identity\Http\Controllers\LoginController;
use App\Modules\Identity\Http\Controllers\LogoutController;
use App\Modules\Identity\Http\Controllers\RegisterUserController;
use App\Modules\Identity\Http\Controllers\ResendVerificationController;
use App\Modules\Identity\Http\Controllers\ResetPasswordController;
use App\Modules\Identity\Http\Controllers\VerifyEmailController;
use Illuminate\Support\Facades\Route;

Route::post('/api/register', RegisterUserController::class)->middleware('throttle:register');
Route::post('/api/login', LoginController::class)->middleware('throttle:login');
Route::post('/api/logout', LogoutController::class);

Route::get('/api/email/verify/{id}/{hash}', VerifyEmailController::class)
    ->where('id', '[0-9]{1,18}')
    ->middleware('throttle:verify-link')
    ->name('verification.verify');
Route::post('/api/email/verification-notification', ResendVerificationController::class)
    ->middleware(['auth', 'throttle:verification-resend']);

Route::post('/api/forgot-password', ForgotPasswordController::class)->middleware('throttle:password-email');
Route::post('/api/reset-password', ResetPasswordController::class)->middleware('throttle:password-reset');
