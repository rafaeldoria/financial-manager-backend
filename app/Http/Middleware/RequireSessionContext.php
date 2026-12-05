<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class RequireSessionContext
{
    public function handle(Request $request, Closure $next): Response
    {
        // Bind changes to the session that served the page data without exposing the CSRF token.
        $context = hash('sha256', $request->session()->token());
        $reading = $request->isMethodSafe();

        if (! $reading && ! hash_equals($context, (string) $request->header('X-Session-Context'))) {
            return response()->json(['message' => 'Reload the page to confirm your session.'], Response::HTTP_CONFLICT);
        }

        $response = $next($request);

        if ($reading) {
            $response->headers->set('X-Session-Context', $context);
        }

        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }
}
