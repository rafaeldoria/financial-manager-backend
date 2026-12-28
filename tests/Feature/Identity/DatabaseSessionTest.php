<?php

namespace Tests\Feature\Identity;

use App\Modules\Identity\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Session;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\UsesBrowserSession;
use Tests\TestCase;

/** Sessions as production stores them: the `database` driver with a 7-day idle lifetime (D1). */
final class DatabaseSessionTest extends TestCase
{
    use RefreshDatabase;
    use UsesBrowserSession;

    private const PASSWORD = 'account passphrase';

    private const LIFETIME_MINUTES = 7 * 24 * 60;

    protected function setUp(): void
    {
        parent::setUp();

        config(['session.driver' => 'database', 'session.lifetime' => self::LIFETIME_MINUTES, 'session.secure' => true]);
        $this->freezeSecond();
    }

    public function test_production_stores_sessions_in_the_database_with_the_tested_lifetime(): void
    {
        $settings = file_get_contents(base_path('fly.toml'));

        $this->assertStringContainsString('SESSION_DRIVER = "database"', $settings);
        $this->assertStringContainsString('SESSION_LIFETIME = "'.self::LIFETIME_MINUTES.'"', $settings);
        $this->assertStringContainsString('CLIENT_IP_HEADER = "Fly-Client-IP"', $settings);
    }

    public function test_the_session_is_stored_in_the_database_and_outlives_the_process(): void
    {
        $user = $this->verifiedUser('first@example.test');
        $session = $this->openBrowser($user);

        $this->assertSame([$user->id], DB::table('sessions')->whereNotNull('user_id')->pluck('user_id')->all());

        // Nothing kept in memory or on the machine filesystem takes part in resolving the next request.
        $this->read($session, '/api/user')->assertOk()->assertJsonPath('email', 'first@example.test');
        $this->read($session, '/api/accounts')->assertOk();
    }

    public function test_the_cookies_keep_their_attributes_and_last_for_the_idle_lifetime(): void
    {
        $session = $this->openBrowser($this->verifiedUser('first@example.test'));

        $this->assertCookies($session);
    }

    public function test_activity_just_before_expiry_renews_the_session_and_both_cookies(): void
    {
        $session = $this->openBrowser($this->verifiedUser('first@example.test'));

        foreach (range(1, 3) as $_) {
            $this->travel(self::LIFETIME_MINUTES * 60 - 1)->seconds();

            $this->assertCookies($this->read($session, '/api/accounts')->assertOk());
        }
    }

    public function test_the_session_expires_after_the_idle_lifetime(): void
    {
        $session = $this->openBrowser($this->verifiedUser('first@example.test'));

        $this->travel(self::LIFETIME_MINUTES * 60 + 1)->seconds();

        $this->read($session, '/api/accounts')->assertUnauthorized();
        $this->read($session, '/api/user')->assertUnauthorized();
    }

    public function test_logout_makes_the_old_cookie_useless(): void
    {
        $user = $this->verifiedUser('first@example.test');
        $session = $this->openBrowser($user);

        $this->useSession($session)->postJson('/api/logout')->assertNoContent();

        $this->assertSame(0, DB::table('sessions')->where('user_id', $user->id)->count());
        $this->read($session, '/api/accounts')->assertUnauthorized();
        $this->read($session, '/api/user')->assertUnauthorized();
    }

    public function test_a_password_reset_ends_the_other_sessions_of_that_user_only(): void
    {
        $user = $this->verifiedUser('first@example.test');
        // One session has only signed in, the other has also been used.
        $idle = $this->openBrowser($user);
        $used = $this->openBrowser($user);
        $this->read($used, '/api/accounts')->assertOk();
        $other = $this->openBrowser($this->verifiedUser('second@example.test'));
        $this->read($other, '/api/accounts')->assertOk();

        $token = Password::broker()->createToken($user);
        $guest = $this->openGuestBrowser();
        $this->useSession($guest)->postJson('/api/reset-password', [
            'token' => $token, 'email' => $user->email, 'password' => 'new account passphrase',
        ])->assertNoContent();

        foreach ([$idle, $used] as $session) {
            $this->read($session, '/api/accounts')->assertUnauthorized();
            $this->read($session, '/api/user')->assertUnauthorized();
        }
        $this->read($other, '/api/accounts')->assertOk();
        $this->read($other, '/api/user')->assertOk()->assertJsonPath('email', 'second@example.test');
    }

    public function test_a_forged_csrf_token_cannot_write_with_a_stored_session(): void
    {
        $session = $this->openBrowser($this->verifiedUser('first@example.test'));
        $context = $this->read($session, '/api/accounts')->headers->get('X-Session-Context');

        $this->useSession($session)->withHeader('X-XSRF-TOKEN', 'forged')->withHeader('X-Session-Context', $context)
            ->postJson('/api/accounts', ['name' => 'Wallet', 'opening_balance' => '1.00'])->assertStatus(419);

        $this->assertSame(0, DB::table('accounts')->count());
    }

    private function assertCookies(TestResponse $response): void
    {
        $expiry = now()->addMinutes(self::LIFETIME_MINUTES)->getTimestamp();

        foreach ([config('session.cookie') => true, 'XSRF-TOKEN' => false] as $name => $httpOnly) {
            $cookie = $response->getCookie($name, false);

            $this->assertSame($expiry, $cookie->getExpiresTime(), $name);
            $this->assertTrue($cookie->isSecure(), $name);
            $this->assertSame('lax', $cookie->getSameSite(), $name);
            $this->assertSame($httpOnly, $cookie->isHttpOnly(), $name);
        }
    }

    private function verifiedUser(string $email): User
    {
        $user = User::query()->create(['email' => $email, 'password' => Hash::make(self::PASSWORD)]);
        $user->markEmailAsVerified();

        return $user;
    }

    private function openBrowser(User $user): TestResponse
    {
        $this->startNewRequest();

        return $this->signInBrowser($user, self::PASSWORD);
    }

    private function openGuestBrowser(): TestResponse
    {
        $this->startNewRequest();

        return $this->getJson('/sanctum/csrf-cookie')->assertNoContent();
    }

    private function read(TestResponse $session, string $uri): TestResponse
    {
        return $this->useSession($session)->getJson($uri);
    }

    private function useSession(TestResponse $session): static
    {
        $this->startNewRequest();

        return $this->useBrowserSession($session);
    }

    /** Drops what the test application keeps between requests, as a new PHP process would. */
    private function startNewRequest(): void
    {
        Auth::forgetGuards();
        $this->app->forgetInstance('auth.driver');
        $this->app['session']->forgetDrivers();
        $this->app->forgetInstance('session.store');
        Session::clearResolvedInstance('session.store');
        $this->defaultCookies = [];
        $this->unencryptedCookies = [];
    }
}
