<?php

namespace Tests\Feature\Identity;

use App\Modules\Identity\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Hash;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

final class RegisterUserTest extends TestCase
{
    use RefreshDatabase;

    private const PASSWORD = 'testpass';

    public function test_registration_limits_attempts_before_creating_an_account(): void
    {
        $this->freezeTime();

        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->postJson('/api/register', [])->assertUnprocessable();
        }

        $credentials = ['email' => 'first@example.test', 'password' => self::PASSWORD];
        $this->postJson('/api/register', $credentials)->assertTooManyRequests()->assertHeader('Retry-After', '60');
        $this->assertDatabaseEmpty('users');

        $this->travel(61)->seconds();
        $this->postJson('/api/register', $credentials)->assertNoContent(201);
        $this->assertDatabaseCount('users', 1);
    }

    public function test_registration_uses_the_csrf_cookie_and_creates_an_unverified_account(): void
    {
        // Exercise the real CSRF middleware, which Laravel bypasses in the testing environment.
        $this->app->instance('env', 'local');

        $csrf = $this->getJson('/sanctum/csrf-cookie')->assertNoContent();
        $this->withUnencryptedCookie(config('session.cookie'), $csrf->getCookie(config('session.cookie'), false)->getValue())
            ->withHeader('X-XSRF-TOKEN', $csrf->getCookie('XSRF-TOKEN', false)->getValue())
            ->postJson('/api/register', [
                'email' => 'first@example.test',
                'password' => self::PASSWORD,
                'email_verified_at' => now()->toISOString(),
            ])->assertNoContent(201);

        $user = User::query()->sole();
        $this->assertSame('first@example.test', $user->email);
        $this->assertNull($user->email_verified_at);
        $this->assertTrue(Hash::check(self::PASSWORD, $user->password));
        $this->assertGuest();
    }

    #[DataProvider('invalidCredentials')]
    public function test_invalid_credentials_do_not_create_an_account(array $credentials, array $fields): void
    {
        $this->postJson('/api/register', $credentials)
            ->assertUnprocessable()
            ->assertJsonValidationErrors($fields);

        $this->assertDatabaseEmpty('users');
    }

    public static function invalidCredentials(): array
    {
        return [
            'missing' => [[], ['email', 'password']],
            'invalid email and seven-character password' => [['email' => 'invalid', 'password' => 'testpas'], ['email', 'password']],
            'non-string password' => [['email' => 'valid@example.test', 'password' => ['invalid']], ['password']],
            'over bcrypt byte limit' => [['email' => 'valid@example.test', 'password' => str_repeat('é', 37)], ['password']],
            'null character' => [['email' => 'valid@example.test', 'password' => self::PASSWORD."\0"], ['password']],
        ];
    }

    public function test_registering_a_second_account_and_rejecting_a_duplicate_preserve_the_first_account(): void
    {
        $this->postJson('/api/register', [
            'email' => 'first@example.test',
            'password' => self::PASSWORD,
        ])->assertNoContent(201);
        $first = User::query()->sole();

        $this->postJson('/api/register', [
            'email' => 'second@example.test',
            'password' => 'different registration passphrase',
        ])->assertNoContent(201);
        $this->assertSame($first->getRawOriginal(), $first->fresh()->getRawOriginal());

        $this->postJson('/api/register', [
            'email' => 'FIRST@example.test',
            'password' => 'attempted replacement password',
        ])->assertUnprocessable()->assertJsonValidationErrors('email');

        $this->assertSame($first->getRawOriginal(), $first->fresh()->getRawOriginal());
        $this->assertDatabaseHas('users', ['email' => 'second@example.test', 'email_verified_at' => null]);
        $this->assertDatabaseCount('users', 2);
    }

    public function test_registration_stores_the_email_in_lowercase(): void
    {
        $this->postJson('/api/register', ['email' => 'First.User@Example.TEST', 'password' => self::PASSWORD])->assertNoContent(201);

        $this->assertSame('first.user@example.test', User::query()->sole()->email);
    }

    public function test_the_database_enforces_case_insensitive_email_uniqueness(): void
    {
        User::query()->create(['email' => 'first@example.test', 'password' => Hash::make(self::PASSWORD)]);

        $this->expectException(UniqueConstraintViolationException::class);
        User::query()->create(['email' => 'First@Example.TEST', 'password' => Hash::make(self::PASSWORD)]);
    }

    public function test_database_write_failures_do_not_expose_account_data(): void
    {
        Exceptions::fake();
        config(['app.debug' => true]);
        $email = 'private-account@example.test';
        $passwordHash = null;

        DB::connection()->beforeExecuting(function (string $sql, array $bindings) use (&$passwordHash): void {
            if (str_starts_with($sql, 'insert into "users"')) {
                $passwordHash = $bindings[1];

                throw new QueryException('pgsql', $sql, $bindings, new RuntimeException('Write failed.'));
            }
        });

        $response = $this->postJson('/api/register', ['email' => $email, 'password' => self::PASSWORD])
            ->assertInternalServerError();

        $this->assertTrue(Hash::check(self::PASSWORD, $passwordHash));
        $response->assertDontSee($email)->assertDontSee($passwordHash)->assertDontSee(self::PASSWORD);
        Exceptions::assertReportedCount(1);
        Exceptions::assertReported(QueryException::class);
        $this->assertDatabaseEmpty('users');
    }

    public function test_missing_and_invalid_csrf_protection_cannot_create_an_account(): void
    {
        $this->app->instance('env', 'local');
        $credentials = ['email' => 'first@example.test', 'password' => self::PASSWORD];

        $this->postJson('/api/register', $credentials)->assertStatus(419);
        $this->withHeader('Sec-Fetch-Site', 'cross-site')
            ->withHeader('X-XSRF-TOKEN', 'invalid')
            ->postJson('/api/register', $credentials)->assertStatus(419);

        $this->assertDatabaseEmpty('users');
    }
}
