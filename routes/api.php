<?php

use App\Http\Middleware\AcceptJson;
use App\Http\Middleware\RequireSessionContext;
use App\Modules\Accounts\Http\Controllers\AccountController;
use App\Modules\Entries\Http\Controllers\CategoryController;
use App\Modules\Identity\Http\Controllers\CurrentUserController;
use App\Modules\Identity\Http\Controllers\ListTimeZonesController;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;

Route::get('/health', function () {
    try {
        DB::select('SELECT 1');
    } catch (QueryException) {
        return response()->json(['status' => 'unavailable', 'database' => 'disconnected'], 503);
    }

    return response()->json(['status' => 'ok', 'database' => 'connected']);
});

Route::get('/time-zones', ListTimeZonesController::class);
Route::get('/user', CurrentUserController::class)->middleware('auth:sanctum');

Route::middleware([AcceptJson::class, 'auth:sanctum', 'verified', RequireSessionContext::class])->group(function (): void {
    Route::get('/categories', [CategoryController::class, 'index']);
    Route::post('/categories', [CategoryController::class, 'store']);
    Route::get('/categories/{category}', [CategoryController::class, 'show'])->whereNumber('category');
    Route::patch('/categories/{category}', [CategoryController::class, 'update'])->whereNumber('category');
    Route::delete('/categories/{category}', [CategoryController::class, 'destroy'])->whereNumber('category');

    Route::get('/accounts', [AccountController::class, 'index']);
    Route::post('/accounts', [AccountController::class, 'store']);
    Route::get('/accounts/{account}', [AccountController::class, 'show'])->whereNumber('account');
    Route::patch('/accounts/{account}', [AccountController::class, 'update'])->whereNumber('account');
    Route::delete('/accounts/{account}', [AccountController::class, 'destroy'])->whereNumber('account');
});
