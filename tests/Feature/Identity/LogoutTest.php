<?php

namespace Tests\Feature\Identity;

use App\Modules\Identity\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\UsesBrowserSession;
use Tests\TestCase;

final class LogoutTest extends TestCase
{
    use RefreshDatabase;
    use UsesBrowserSession;

    private const PASSWORD = 'account passphrase';

    public function test_logout_ends_only_its_own_session_and_rotates_the_session_and_csrf_token(): void
    {
        $first = $this->signInBrowser($this->verifiedUser('first@example.test'), self::PASSWORD);
        $this->defaultCookies = [];
        $this->unencryptedCookies = [];
        $second = $this->signInBrowser($this->verifiedUser('second@example.test'), self::PASSWORD);

        $this->useBrowserSession($first);
        $this->readFinancialData($first)->assertOk();

        $logout = $this->useBrowserSession($first)->postJson('/api/logout')->assertNoContent();

        $this->assertNotSame($first->getCookie(config('session.cookie'), false)->getValue(), $logout->getCookie(config('session.cookie'), false)->getValue());
        $this->assertNotSame($first->getCookie('XSRF-TOKEN', false)->getValue(), $logout->getCookie('XSRF-TOKEN', false)->getValue());

        $this->readFinancialData($first)->assertUnauthorized();
        $this->readCurrentUser($first)->assertUnauthorized();
        $this->readCurrentUser($second)->assertOk()->assertJsonPath('email', 'second@example.test');
        $this->readFinancialData($second)->assertOk();
    }

    public function test_logout_without_valid_csrf_protection_keeps_the_session(): void
    {
        $session = $this->signInBrowser($this->verifiedUser('first@example.test'), self::PASSWORD);

        $this->useBrowserSession($session)->withHeader('X-XSRF-TOKEN', 'forged')->postJson('/api/logout')->assertStatus(419);
        $this->readCurrentUser($session)->assertOk();
    }

    public function test_logging_out_without_a_session_is_harmless(): void
    {
        $this->app->instance('env', 'local');
        $csrf = $this->withCredentials()->withHeader('Referer', url('/login'))->getJson('/sanctum/csrf-cookie')->assertNoContent();

        $this->useBrowserSession($csrf)->postJson('/api/logout')->assertNoContent();
    }

    private function verifiedUser(string $email): User
    {
        $user = User::query()->create(['email' => $email, 'password' => Hash::make(self::PASSWORD)]);
        $user->markEmailAsVerified();

        return $user;
    }

    private function readCurrentUser(TestResponse $session): TestResponse
    {
        return $this->resetClient($session)->getJson('/api/user');
    }

    private function readFinancialData(TestResponse $session): TestResponse
    {
        return $this->resetClient($session)->getJson('/api/accounts');
    }

    private function resetClient(TestResponse $session): static
    {
        Auth::forgetGuards();
        $this->app['session.store']->flush();

        return $this->useBrowserSession($session);
    }
}
