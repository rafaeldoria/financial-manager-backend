<?php

namespace App\Modules\Accounts\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class AcceptJson
{
    public function handle(Request $request, Closure $next): Response
    {
        // Use JSON authentication and verification errors for every Accounts API client.
        $request->headers->set('Accept', 'application/json');

        return $next($request);
    }
}
