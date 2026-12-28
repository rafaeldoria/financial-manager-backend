<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Sets the client address that rate limits and sessions use, when a platform proxy sits in front of the application.
 *
 * The platform header names whoever connected to the platform. For requests proxied by the web host that is the web
 * host itself, which names the visitor in X-Real-IP. That header is believed only together with the shared secret,
 * because the API also answers direct requests. X-Forwarded-For is never used.
 */
final class ResolveClientAddress
{
    public function handle(Request $request, Closure $next): Response
    {
        $platformHeader = (string) config('app.client_ip_header');

        if ($platformHeader === '') {
            return $next($request);
        }

        $secret = (string) config('app.origin_secret');
        $fromWebHost = $secret !== '' && hash_equals($secret, (string) $request->headers->get('X-Origin-Secret'));

        $address = $this->address($fromWebHost ? $request->headers->get('X-Real-IP') : null)
            ?? $this->address($request->headers->get($platformHeader));

        if ($address !== null) {
            $request->server->set('REMOTE_ADDR', $address);
        }

        // With proxies trusted, this header would take precedence over the address resolved here.
        $request->headers->remove('X-Forwarded-For');

        return $next($request);
    }

    private function address(?string $value): ?string
    {
        return filter_var($value, FILTER_VALIDATE_IP) === false ? null : $value;
    }
}
