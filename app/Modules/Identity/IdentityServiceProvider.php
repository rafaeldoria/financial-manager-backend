<?php

namespace App\Modules\Identity;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Laravel\Sanctum\Sanctum;
use Symfony\Component\HttpFoundation\Response;

final class IdentityServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Sanctum::getAccessTokenFromRequestUsing(static fn () => null);

        RateLimiter::for('register', fn (Request $request) => Limit::perMinute(5)->by($request->ip()));

        // Failed attempts count against the address and against the address-and-email pair, so one shared address cannot lock out every account.
        RateLimiter::for('login', fn (Request $request) => [
            Limit::perMinute(20)->by($request->ip())->after($this->failedLogin(...)),
            Limit::perMinute(5)->by(mb_strtolower(is_string($email = $request->input('email')) ? $email : '').'|'.$request->ip())->after($this->failedLogin(...)),
        ]);
    }

    private function failedLogin(Response $response): bool
    {
        return $response->getStatusCode() === Response::HTTP_UNAUTHORIZED;
    }
}
