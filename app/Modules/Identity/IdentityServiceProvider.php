<?php

namespace App\Modules\Identity;

use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\URL;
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

        RateLimiter::for('verify-link', fn (Request $request) => Limit::perMinute(10)->by($request->ip()));
        RateLimiter::for('verification-resend', fn (Request $request) => Limit::perMinute(6)->by($request->user()?->getAuthIdentifier() ?? $request->ip()));
        RateLimiter::for('password-email', fn (Request $request) => Limit::perMinute(5)->by($request->ip()));
        RateLimiter::for('password-reset', fn (Request $request) => Limit::perMinute(5)->by($request->ip()));

        // Links start from APP_URL, so they reach the SPA's public origin whatever host served the request that sent them.
        VerifyEmail::createUrlUsing(fn ($notifiable) => $this->appUrl().URL::temporarySignedRoute(
            'verification.verify',
            now()->addMinutes((int) config('auth.verification.expire', 60)),
            ['id' => $notifiable->getKey(), 'hash' => sha1($notifiable->getEmailForVerification())],
            absolute: false,
        ));
        ResetPassword::createUrlUsing(fn ($notifiable, string $token) => $this->appUrl().'/reset-password/'.$token.'?'.http_build_query(['email' => $notifiable->getEmailForPasswordReset()]));
    }

    private function appUrl(): string
    {
        return rtrim((string) config('app.url'), '/');
    }

    private function failedLogin(Response $response): bool
    {
        return $response->getStatusCode() === Response::HTTP_UNAUTHORIZED;
    }
}
