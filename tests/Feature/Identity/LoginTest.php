<?php

namespace Tests\Feature\Identity;

use App\Modules\Identity\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Hash;
use Illuminate\Testing\TestResponse;
use RuntimeException;
use Tests\TestCase;

final class LoginTest extends TestCase
{
    use RefreshDatabase;

    private const EMAIL = 'first@example.test';

    private const PASSWORD = 'first account passphrase';

    private const SECOND_EMAIL = 'second@example.test';

    private const SECOND_PASSWORD = 'second account passphrase';

    public function test_login_rotates_the_session_and_each_cookie_only_resolves_its_own_account(): void
    {
        $this->createAccount(self::EMAIL, self::PASSWORD);
        $this->createAccount(self::SECOND_EMAIL, self::SECOND_PASSWORD);

        $firstGuest = $this->startBrowserSession();
        $firstLogin = $this->postJson('/api/login', $this->credentials())->assertNoContent();
        $this->assertNotSame($firstGuest->getCookie(config('session.cookie'))->getValue(), $firstLogin->getCookie(config('session.cookie'))->getValue());
        $this->assertGuestSession($firstGuest);
        $this->readCurrentUser($firstLogin)->assertOk()->assertExactJson(['email' => self::EMAIL, 'email_verified' => false]);

        $secondGuest = $this->startBrowserSession();
        $this->assertGuestSession($secondGuest);
        $secondLogin = $this->postJson('/api/login', $this->credentials(self::SECOND_EMAIL, self::SECOND_PASSWORD))->assertNoContent();

        $this->readCurrentUser($secondLogin)->assertOk()->assertExactJson(['email' => self::SECOND_EMAIL, 'email_verified' => false]);
        $this->readCurrentUser($firstLogin)->assertOk()->assertExactJson(['email' => self::EMAIL, 'email_verified' => false]);
    }

    public function test_login_matches_the_email_in_any_case(): void
    {
        $this->createAccount(self::EMAIL, self::PASSWORD);
        $this->createAccount(self::SECOND_EMAIL, self::SECOND_PASSWORD);
        $this->startBrowserSession();

        $login = $this->postJson('/api/login', $this->credentials('First@Example.TEST'))->assertNoContent();

        $this->readCurrentUser($login)->assertOk()->assertExactJson(['email' => self::EMAIL, 'email_verified' => false]);
    }

    public function test_unknown_email_wrong_password_and_password_from_another_account_share_a_generic_error(): void
    {
        $this->createAccount(self::EMAIL, self::PASSWORD);
        $this->createAccount(self::SECOND_EMAIL, self::SECOND_PASSWORD);
        $guest = $this->startBrowserSession();

        foreach ([
            $this->credentials('unknown@example.test'),
            $this->credentials(password: 'wrong account passphrase'),
            $this->credentials(password: self::SECOND_PASSWORD),
            $this->credentials(password: self::PASSWORD."\0"),
        ] as $credentials) {
            $this->postJson('/api/login', $credentials)->assertUnauthorized()
                ->assertExactJson(['message' => 'The email address or password is incorrect.']);
            $this->assertGuestSession($guest);
        }
    }

    public function test_repeated_failures_block_even_valid_credentials_until_the_cooldown_expires(): void
    {
        $this->createAccount(self::EMAIL, self::PASSWORD);
        $guest = $this->startBrowserSession();
        $this->freezeTime();

        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->postJson('/api/login', $this->credentials(password: 'wrong account passphrase'))->assertUnauthorized();
        }

        $this->postJson('/api/login', $this->credentials())->assertTooManyRequests()->assertHeader('Retry-After', '60');
        $this->assertGuestSession($guest);

        $this->travel(61)->seconds();
        $login = $this->postJson('/api/login', $this->credentials())->assertNoContent();
        $this->readCurrentUser($login)->assertOk()->assertExactJson(['email' => self::EMAIL, 'email_verified' => false]);
    }

    public function test_failures_against_one_account_do_not_block_another_account(): void
    {
        $this->createAccount(self::EMAIL, self::PASSWORD);
        $this->createAccount(self::SECOND_EMAIL, self::SECOND_PASSWORD);
        $this->startBrowserSession();
        $this->freezeTime();

        foreach (range(1, 5) as $_) {
            $this->postJson('/api/login', $this->credentials(password: 'wrong account passphrase'))->assertUnauthorized();
        }
        $this->postJson('/api/login', $this->credentials())->assertTooManyRequests();

        $this->postJson('/api/login', $this->credentials(self::SECOND_EMAIL, self::SECOND_PASSWORD))->assertNoContent();
    }

    public function test_one_address_cannot_spray_failures_across_many_accounts(): void
    {
        $this->createAccount(self::EMAIL, self::PASSWORD);
        $this->startBrowserSession();
        $this->freezeTime();

        foreach (range(1, 20) as $number) {
            $this->postJson('/api/login', $this->credentials("nobody{$number}@example.test", 'wrong account passphrase'))->assertUnauthorized();
        }

        $this->postJson('/api/login', $this->credentials())->assertTooManyRequests();
    }

    public function test_a_malformed_email_is_a_validation_error_and_never_a_server_error(): void
    {
        $this->startBrowserSession();

        $this->postJson('/api/login', ['email' => ['a@example.test'], 'password' => 'wrong account passphrase'])
            ->assertUnprocessable()->assertJsonValidationErrors('email');
    }

    public function test_invalid_input_missing_csrf_and_invalid_csrf_cannot_establish_a_session(): void
    {
        $this->createAccount(self::EMAIL, self::PASSWORD);
        $guest = $this->startBrowserSession();

        $this->postJson('/api/login', ['email' => 'invalid', 'password' => ['invalid']])
            ->assertUnprocessable()->assertJsonValidationErrors(['email', 'password']);

        $this->withoutHeader('X-XSRF-TOKEN')->postJson('/api/login', $this->credentials())->assertStatus(419);
        $this->withHeader('Sec-Fetch-Site', 'cross-site')->withHeader('X-XSRF-TOKEN', 'invalid')
            ->postJson('/api/login', $this->credentials())->assertStatus(419);
        $this->assertGuestSession($guest);
        $this->withToken('invalid')->getJson('/api/user')->assertUnauthorized();
    }

    public function test_failed_credential_query_does_not_expose_account_data(): void
    {
        $this->createAccount(self::EMAIL, self::PASSWORD);
        $guest = $this->startBrowserSession();
        Exceptions::fake();
        config(['app.debug' => true]);
        DB::connection()->beforeExecuting(function (string $sql, array $bindings): void {
            if (str_starts_with($sql, 'select * from `users`') && in_array(self::EMAIL, $bindings, true)) {
                throw new QueryException('mysql', $sql, $bindings, new RuntimeException('Lookup failed.'));
            }
        });

        $this->postJson('/api/login', $this->credentials())->assertInternalServerError()
            ->assertDontSee(self::EMAIL)->assertDontSee(self::PASSWORD);
        Exceptions::assertReportedCount(1);
        Exceptions::assertReported(QueryException::class);
        $this->assertGuestSession($guest);
    }

    private function createAccount(string $email, string $password): void
    {
        User::query()->create(['email' => $email, 'password' => Hash::make($password)]);
    }

    private function credentials(string $email = self::EMAIL, string $password = self::PASSWORD): array
    {
        return ['email' => $email, 'password' => $password];
    }

    private function startBrowserSession(): TestResponse
    {
        $this->app->instance('env', 'local');
        Auth::forgetGuards();
        $this->app['session.store']->flush();
        $this->defaultCookies = [];
        $this->unencryptedCookies = [];

        $csrf = $this->withCredentials()->withHeader('Referer', url('/login'))
            ->getJson('/sanctum/csrf-cookie')->assertNoContent();

        $this->withSessionCookie($csrf)->withHeader('X-XSRF-TOKEN', $csrf->getCookie('XSRF-TOKEN', false)->getValue());

        return $csrf;
    }

    private function readCurrentUser(TestResponse $session): TestResponse
    {
        // Reset the in-memory guard and session attributes retained by the test application.
        Auth::forgetGuards();
        $this->app['session.store']->flush();

        return $this->withSessionCookie($session)->getJson('/api/user');
    }

    private function assertGuestSession(TestResponse $session): void
    {
        $this->readCurrentUser($session)->assertUnauthorized();
    }

    private function withSessionCookie(TestResponse $session): static
    {
        $name = config('session.cookie');

        return $this->withUnencryptedCookie($name, $session->getCookie($name, false)->getValue());
    }
}
