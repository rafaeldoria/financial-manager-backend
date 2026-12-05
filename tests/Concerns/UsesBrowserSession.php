<?php

namespace Tests\Concerns;

use App\Modules\Identity\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Testing\TestResponse;

trait UsesBrowserSession
{
    private function signInBrowser(User $user, string $password): TestResponse
    {
        $this->app->instance('env', 'local');
        Auth::forgetGuards();
        $this->app['session.store']->flush();

        $this->withCredentials()->withHeader('Referer', url('/login'));
        $guestSession = $this->getJson('/sanctum/csrf-cookie')->assertNoContent();
        $session = $this->useBrowserSession($guestSession)
            ->postJson('/api/login', ['email' => $user->email, 'password' => $password])
            ->assertNoContent();

        Auth::forgetGuards();
        $this->app['session.store']->flush();
        $this->useBrowserSession($session);

        return $session;
    }

    private function useBrowserSession(TestResponse $session): static
    {
        $cookie = config('session.cookie');

        return $this->withUnencryptedCookie($cookie, $session->getCookie($cookie, false)->getValue())
            ->withHeader('X-XSRF-TOKEN', $session->getCookie('XSRF-TOKEN', false)->getValue());
    }
}
