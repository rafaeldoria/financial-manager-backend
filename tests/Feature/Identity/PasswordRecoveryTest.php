<?php

namespace Tests\Feature\Identity;

use App\Modules\Identity\Models\User;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Contracts\Notifications\Dispatcher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use RuntimeException;
use Tests\TestCase;

final class PasswordRecoveryTest extends TestCase
{
    use RefreshDatabase;

    private const OLD_PASSWORD = 'old account passphrase';

    private const NEW_PASSWORD = 'new account passphrase';

    private const GENERIC = 'If the address belongs to a verified account, a reset link is on its way.';

    public function test_only_a_verified_address_receives_a_link_and_every_answer_is_the_same(): void
    {
        Notification::fake();
        $verified = $this->user('verified@example.test', verified: true);
        $unverified = $this->user('unverified@example.test');

        foreach (['verified@example.test', 'unverified@example.test', 'unknown@example.test'] as $email) {
            $this->postJson('/api/forgot-password', ['email' => $email])->assertOk()->assertExactJson(['message' => self::GENERIC]);
        }

        Notification::assertSentToTimes($verified, ResetPassword::class, 1);
        Notification::assertNotSentTo($unverified, ResetPassword::class);
        Notification::assertCount(1);
    }

    public function test_the_broker_throttle_answers_like_a_success_and_sends_nothing_more(): void
    {
        Notification::fake();
        $user = $this->user('verified@example.test', verified: true);

        $this->postJson('/api/forgot-password', ['email' => $user->email])->assertOk()->assertExactJson(['message' => self::GENERIC]);
        $this->postJson('/api/forgot-password', ['email' => $user->email])->assertOk()->assertExactJson(['message' => self::GENERIC]);

        Notification::assertSentToTimes($user, ResetPassword::class, 1);
    }

    public function test_a_mail_failure_is_logged_without_details_and_answers_the_same(): void
    {
        $this->mock(Dispatcher::class)->shouldReceive('send')->andThrow(new RuntimeException('provider rejected verified@example.test'));
        Log::spy();
        $this->user('verified@example.test', verified: true);

        $this->postJson('/api/forgot-password', ['email' => 'verified@example.test'])->assertOk()->assertExactJson(['message' => self::GENERIC]);

        Log::shouldHaveReceived('error')->once()->withArgs(fn (string $message, array $context) => ! str_contains(json_encode($context), 'example.test'));
    }

    public function test_the_request_validates_the_address_and_is_rate_limited_by_ip(): void
    {
        Notification::fake();
        $this->freezeTime();

        $this->postJson('/api/forgot-password', [])->assertUnprocessable()->assertJsonValidationErrors('email');
        $this->postJson('/api/forgot-password', ['email' => 'not-an-email'])->assertUnprocessable();
        for ($attempt = 0; $attempt < 3; $attempt++) {
            $this->postJson('/api/forgot-password', ['email' => 'unknown@example.test'])->assertOk();
        }

        $this->postJson('/api/forgot-password', ['email' => 'unknown@example.test'])->assertTooManyRequests()->assertHeader('Retry-After');
        $this->travel(61)->seconds();
        $this->postJson('/api/forgot-password', ['email' => 'unknown@example.test'])->assertOk();
    }

    public function test_the_link_points_to_the_spa_and_the_token_sets_the_password_once(): void
    {
        config(['app.url' => 'https://app.example.test']);
        Notification::fake();
        $user = $this->user('verified@example.test', verified: true);
        $other = $this->user('other@example.test', verified: true);
        $otherHash = $other->password;
        $this->postJson('/api/forgot-password', ['email' => $user->email])->assertOk();

        $token = null;
        Notification::assertSentTo($user, ResetPassword::class, function (ResetPassword $notification) use ($user, &$token) {
            $token = $notification->token;
            $this->assertSame(
                'https://app.example.test/reset-password/'.$token.'?email=verified%40example.test',
                $notification->toMail($user)->actionUrl,
            );

            return true;
        });

        $this->postJson('/api/reset-password', ['token' => $token, 'email' => $user->email, 'password' => self::NEW_PASSWORD])->assertNoContent();

        $this->assertTrue(Hash::check(self::NEW_PASSWORD, $user->fresh()->password));
        $this->assertSame($otherHash, $other->fresh()->password);
        $this->postJson('/api/login', ['email' => $user->email, 'password' => self::NEW_PASSWORD])->assertNoContent();
        $this->postJson('/api/login', ['email' => $user->email, 'password' => self::OLD_PASSWORD])->assertUnauthorized();
        $this->postJson('/api/reset-password', ['token' => $token, 'email' => $user->email, 'password' => 'another passphrase'])
            ->assertUnprocessable()->assertJsonValidationErrors('email');
        $this->assertTrue(Hash::check(self::NEW_PASSWORD, $user->fresh()->password));
    }

    public function test_forgot_and_reset_match_the_email_in_any_case(): void
    {
        Notification::fake();
        $user = $this->user('verified@example.test', verified: true);
        $other = $this->user('other@example.test', verified: true);
        $otherHash = $other->password;

        $this->postJson('/api/forgot-password', ['email' => 'Verified@Example.TEST'])->assertOk()->assertExactJson(['message' => self::GENERIC]);
        $token = null;
        Notification::assertSentTo($user, ResetPassword::class, function (ResetPassword $notification) use (&$token) {
            $token = $notification->token;

            return true;
        });
        Notification::assertCount(1);

        $this->postJson('/api/reset-password', ['token' => $token, 'email' => 'VERIFIED@example.test', 'password' => self::NEW_PASSWORD])->assertNoContent();

        $this->assertTrue(Hash::check(self::NEW_PASSWORD, $user->fresh()->password));
        $this->assertSame($otherHash, $other->fresh()->password);
    }

    public function test_wrong_expired_and_foreign_tokens_and_unknown_or_unverified_addresses_fail_alike(): void
    {
        Notification::fake();
        $user = $this->user('verified@example.test', verified: true);
        $other = $this->user('other@example.test', verified: true);
        $unverified = $this->user('unverified@example.test');
        $token = $this->requestToken($user);
        $otherToken = $this->requestToken($other);
        $unverifiedToken = Password::broker()->createToken($unverified);

        $message = 'This password reset link is invalid or has expired.';
        foreach ([
            ['wrong', $user->email],
            [$otherToken, $user->email],
            [$token, 'unknown@example.test'],
            [$unverifiedToken, $unverified->email],
        ] as [$candidate, $email]) {
            $this->postJson('/api/reset-password', ['token' => $candidate, 'email' => $email, 'password' => self::NEW_PASSWORD])
                ->assertUnprocessable()->assertJsonPath('errors.email.0', $message);
        }

        $this->travel(61)->minutes();
        $this->postJson('/api/reset-password', ['token' => $token, 'email' => $user->email, 'password' => self::NEW_PASSWORD])
            ->assertUnprocessable()->assertJsonPath('errors.email.0', $message);
        $this->assertTrue(Hash::check(self::OLD_PASSWORD, $user->fresh()->password));
        $this->assertTrue(Hash::check(self::OLD_PASSWORD, $unverified->fresh()->password));
    }

    public function test_the_new_password_must_follow_the_password_policy(): void
    {
        Notification::fake();
        $user = $this->user('verified@example.test', verified: true);
        $token = $this->requestToken($user);

        foreach (['short', str_repeat('a', 73), "valid passphrase\0", ''] as $password) {
            $this->postJson('/api/reset-password', ['token' => $token, 'email' => $user->email, 'password' => $password])
                ->assertUnprocessable()->assertJsonValidationErrors('password');
        }

        $this->assertTrue(Hash::check(self::OLD_PASSWORD, $user->fresh()->password));
        $this->postJson('/api/reset-password', ['token' => $token, 'email' => $user->email, 'password' => self::NEW_PASSWORD])->assertNoContent();
    }

    public function test_the_reset_is_rate_limited_by_ip(): void
    {
        $this->freezeTime();

        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->postJson('/api/reset-password', ['token' => 'wrong', 'email' => 'unknown@example.test', 'password' => self::NEW_PASSWORD])->assertUnprocessable();
        }

        $this->postJson('/api/reset-password', ['token' => 'wrong', 'email' => 'unknown@example.test', 'password' => self::NEW_PASSWORD])
            ->assertTooManyRequests()->assertHeader('Retry-After');
    }

    private function user(string $email, bool $verified = false): User
    {
        $user = User::query()->create(['email' => $email, 'password' => Hash::make(self::OLD_PASSWORD)]);
        if ($verified) {
            $user->markEmailAsVerified();
        }

        return $user;
    }

    private function requestToken(User $user): string
    {
        $token = null;
        $this->postJson('/api/forgot-password', ['email' => $user->email])->assertOk();
        Notification::assertSentTo($user, ResetPassword::class, function (ResetPassword $notification) use (&$token) {
            $token = $notification->token;

            return true;
        });

        return $token;
    }
}
