<?php

use App\Http\Controllers\EntryController;
use App\Http\Middleware\AcceptJson;
use App\Http\Middleware\RequireSessionContext;
use App\Modules\Accounts\Http\Controllers\AccountController;
use App\Modules\Accounts\Http\Controllers\TransferController;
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

    Route::post('/accounts/{account}/archive', [AccountController::class, 'archive'])->whereNumber('account');
    Route::post('/accounts/{account}/reactivate', [AccountController::class, 'reactivate'])->whereNumber('account');

    Route::get('/transfers', [TransferController::class, 'index']);
    Route::post('/transfers', [TransferController::class, 'store']);
    Route::get('/transfers/{transfer}', [TransferController::class, 'show'])->whereNumber('transfer');
    Route::patch('/transfers/{transfer}', [TransferController::class, 'update'])->whereNumber('transfer');
    Route::delete('/transfers/{transfer}', [TransferController::class, 'destroy'])->whereNumber('transfer');

    foreach (['income' => 'income', 'expenses' => 'expense'] as $path => $type) {
        Route::get('/'.$path, [EntryController::class, 'index'])->defaults('type', $type);
        Route::post('/'.$path, [EntryController::class, 'store'])->defaults('type', $type);
        Route::get('/'.$path.'/{entry}', [EntryController::class, 'show'])->whereNumber('entry')->defaults('type', $type);
        Route::patch('/'.$path.'/{entry}', [EntryController::class, 'update'])->whereNumber('entry')->defaults('type', $type);
        Route::delete('/'.$path.'/{entry}', [EntryController::class, 'destroy'])->whereNumber('entry')->defaults('type', $type);
    }
});
