<?php

use App\Http\Middleware\AcceptJson;
use App\Http\Middleware\ResolveClientAddress;
use Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->append(ResolveClientAddress::class);
        $middleware->statefulApi();
        $middleware->throttleApi();
        $middleware->prependToPriorityList(AuthenticatesRequests::class, AcceptJson::class);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );

        // Query exceptions carry their SQL bindings (emails, password hashes, amounts): log only the error codes and never render them.
        $exceptions->reportable(function (QueryException $exception): void {
            Log::error('Database query failed.', [
                'sqlstate' => $exception->errorInfo[0] ?? null,
                'driver_code' => $exception->errorInfo[1] ?? null,
            ]);
        })->stop();
        $exceptions->render(fn (QueryException $exception) => response()->json(['message' => 'Server Error'], 500));
    })
    ->create();
