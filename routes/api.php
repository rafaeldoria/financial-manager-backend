<?php

use App\Http\Controllers\CashFlowPreparation;
use App\Http\Controllers\EntryController;
use App\Http\Controllers\InstallmentWrites;
use App\Http\Controllers\RecurrenceWrites;
use App\Http\Middleware\AcceptJson;
use App\Http\Middleware\RequireSessionContext;
use App\Modules\Accounts\Http\Controllers\AccountController;
use App\Modules\Accounts\Http\Controllers\TransferController;
use App\Modules\Entries\Http\Controllers\CategoryController;
use App\Modules\Entries\Http\Controllers\InstallmentController;
use App\Modules\Entries\Http\Controllers\RecurrenceController;
use App\Modules\Identity\Http\Controllers\CurrentUserController;
use App\Modules\Identity\Http\Controllers\ListTimeZonesController;
use App\Modules\Reporting\Http\Controllers\CashFlowController;
use App\Modules\Reporting\Http\Controllers\DashboardController;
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

    Route::get('/recurrences', [RecurrenceController::class, 'index']);
    Route::post('/recurrences', [RecurrenceWrites::class, 'store']);
    Route::get('/recurrences/{series}', [RecurrenceController::class, 'show'])->whereNumber('series');
    Route::post('/recurrences/{series}/occurrences', [RecurrenceWrites::class, 'occurrences'])->whereNumber('series');
    Route::post('/recurrences/{series}/preview', [RecurrenceController::class, 'preview'])->whereNumber('series');
    Route::patch('/recurrences/{series}', [RecurrenceWrites::class, 'update'])->whereNumber('series');

    Route::get('/installments', [InstallmentController::class, 'index']);
    Route::post('/installments', [InstallmentWrites::class, 'store']);
    Route::get('/installments/{plan}', [InstallmentController::class, 'show'])->whereNumber('plan');
    Route::get('/installments/{plan}/items', [InstallmentController::class, 'items'])->whereNumber('plan');
    Route::post('/installments/{plan}/preview', [InstallmentController::class, 'preview'])->whereNumber('plan');
    Route::patch('/installments/{plan}', [InstallmentWrites::class, 'update'])->whereNumber('plan');

    Route::post('/cash-flow/prepare', CashFlowPreparation::class);
    Route::get('/cash-flow/movements', [CashFlowController::class, 'movements']);
    Route::get('/cash-flow/summary', [CashFlowController::class, 'summary']);

    Route::get('/dashboard/summary', [DashboardController::class, 'summary']);
    Route::get('/dashboard/comparison', [DashboardController::class, 'comparison']);
    Route::get('/dashboard/categories', [DashboardController::class, 'categories']);

    foreach (['income' => 'income', 'expenses' => 'expense'] as $path => $type) {
        Route::get('/'.$path, [EntryController::class, 'index'])->defaults('type', $type);
        Route::post('/'.$path, [EntryController::class, 'store'])->defaults('type', $type);
        Route::get('/'.$path.'/{entry}', [EntryController::class, 'show'])->whereNumber('entry')->defaults('type', $type);
        Route::patch('/'.$path.'/{entry}', [EntryController::class, 'update'])->whereNumber('entry')->defaults('type', $type);
        Route::delete('/'.$path.'/{entry}', [EntryController::class, 'destroy'])->whereNumber('entry')->defaults('type', $type);
    }
});
