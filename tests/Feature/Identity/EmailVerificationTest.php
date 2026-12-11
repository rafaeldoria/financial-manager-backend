<?php

namespace Tests\Feature\Identity;

use App\Modules\Identity\Models\User;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Contracts\Notifications\Dispatcher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\URL;
use RuntimeException;
use Tests\Concerns\CreatesFinancialData;
use Tests\Concerns\UsesBrowserSession;
use Tests\TestCase;

final class EmailVerificationTest extends TestCase
{
    use CreatesFinancialData;
    use RefreshDatabase;
    use UsesBrowserSession;

    public function test_registration_sends_one_verification_notification_to_the_new_user_only(): void
    {
        Notification::fake();
        $other = $this->user('other@example.test');

        $this->postJson('/api/register', ['email' => 'new@example.test', 'password' => 'testpass'])->assertNoContent(201);

        $created = User::query()->where('email', 'new@example.test')->sole();
        Notification::assertSentToTimes($created, VerifyEmail::class, 1);
        Notification::assertNotSentTo($other, VerifyEmail::class);
        Notification::assertCount(1);
    }

    public function test_registration_survives_a_mail_failure_and_logs_without_the_address(): void
    {
        $this->mock(Dispatcher::class)->shouldReceive('send')->andThrow(new RuntimeException('mail down for new@example.test'));
        Log::spy();

        $this->postJson('/api/register', ['email' => 'new@example.test', 'password' => 'testpass'])->assertNoContent(201);

        $this->assertDatabaseHas('users', ['email' => 'new@example.test']);
        Log::shouldHaveReceived('error')->once()->withArgs(fn (string $message, array $context) => ! str_contains(json_encode($context), 'example.test'));
    }

    public function test_the_emailed_link_is_built_from_app_url_and_verifies_only_its_user(): void
    {
        config(['app.url' => 'https://app.example.test']);
        Notification::fake();
        $user = $this->user('first@example.test');
        $other = $this->user('second@example.test');
        $user->sendEmailVerificationNotification();

        $link = null;
        Notification::assertSentTo($user, VerifyEmail::class, function (VerifyEmail $notification) use ($user, &$link) {
            $link = $notification->toMail($user)->actionUrl;

            return true;
        });
        $this->assertStringStartsWith('https://app.example.test/api/email/verify/'.$user->id.'/'.sha1($user->email).'?expires=', $link);

        $this->get(substr($link, strlen('https://app.example.test')))->assertRedirect('https://app.example.test/verify-email?status=verified');

        $this->assertNotNull($user->fresh()->email_verified_at);
        $this->assertNull($other->fresh()->email_verified_at);
    }

    public function test_the_verification_redirects_use_app_url_as_their_origin(): void
    {
        config(['app.url' => 'https://app.example.test']);
        $user = $this->user('first@example.test');

        $this->get(URL::temporarySignedRoute('verification.verify', now()->addHour(), ['id' => $user->id, 'hash' => sha1($user->email)], false))
            ->assertRedirect('https://app.example.test/verify-email?status=verified');
        $this->get('/api/email/verify/'.$user->id.'/'.sha1($user->email))
            ->assertRedirect('https://app.example.test/verify-email?status=invalid');
    }

    public function test_an_already_used_link_still_succeeds_and_changes_nothing(): void
    {
        $user = $this->user('first@example.test');
        $link = $this->signedLink($user);

        $this->get($link)->assertRedirect('/verify-email?status=verified');
        $verifiedAt = $user->fresh()->email_verified_at;
        $this->travel(5)->minutes();
        $this->get($link)->assertRedirect('/verify-email?status=verified');

        $this->assertEquals($verifiedAt, $user->fresh()->email_verified_at);
    }

    public function test_invalid_expired_tampered_and_mismatched_links_verify_nobody(): void
    {
        $user = $this->user('first@example.test');
        $other = $this->user('second@example.test');
        $link = $this->signedLink($user);

        $this->get($link.'x')->assertRedirect('/verify-email?status=invalid');
        $this->get(str_replace('/'.$user->id.'/', '/'.$other->id.'/', $link))->assertRedirect('/verify-email?status=invalid');
        $this->get(URL::temporarySignedRoute('verification.verify', now()->addHour(), ['id' => $user->id, 'hash' => 'wrong'], absolute: false))
            ->assertRedirect('/verify-email?status=invalid');
        $this->get(URL::temporarySignedRoute('verification.verify', now()->addHour(), ['id' => 999999, 'hash' => sha1('x')], absolute: false))
            ->assertRedirect('/verify-email?status=invalid');
        $this->get(URL::temporarySignedRoute('verification.verify', now()->addHour(), ['id' => '99999999999999999', 'hash' => sha1('x')], absolute: false))
            ->assertRedirect('/verify-email?status=invalid');
        $this->get('/api/email/verify/'.$user->id.'/'.sha1($user->email))->assertRedirect('/verify-email?status=invalid');
        $this->travel(61)->minutes();
        $this->get($link)->assertRedirect('/verify-email?status=invalid');

        $this->assertNull($user->fresh()->email_verified_at);
        $this->assertNull($other->fresh()->email_verified_at);
    }

    public function test_resend_requires_a_session_and_sends_to_the_signed_in_user_only(): void
    {
        $this->postJson('/api/email/verification-notification')->assertUnauthorized();

        Notification::fake();
        $user = $this->user('first@example.test');
        $other = $this->user('second@example.test');

        $this->actingAs($user)->postJson('/api/email/verification-notification')->assertNoContent();

        Notification::assertSentToTimes($user, VerifyEmail::class, 1);
        Notification::assertNotSentTo($other, VerifyEmail::class);
    }

    public function test_a_verified_user_is_not_sent_another_email(): void
    {
        Notification::fake();
        $user = $this->user('first@example.test', verified: true);

        $this->actingAs($user)->postJson('/api/email/verification-notification')->assertNoContent();

        Notification::assertNothingSent();
    }

    public function test_resend_is_rate_limited_per_user(): void
    {
        Notification::fake();
        $this->freezeTime();
        $user = $this->user('first@example.test');
        $other = $this->user('second@example.test');

        for ($attempt = 0; $attempt < 6; $attempt++) {
            $this->actingAs($user)->postJson('/api/email/verification-notification')->assertNoContent();
        }

        $this->actingAs($user)->postJson('/api/email/verification-notification')->assertTooManyRequests()->assertHeader('Retry-After');
        $this->actingAs($other)->postJson('/api/email/verification-notification')->assertNoContent();
        Notification::assertSentToTimes($user, VerifyEmail::class, 6);

        $this->travel(61)->seconds();
        $this->actingAs($user)->postJson('/api/email/verification-notification')->assertNoContent();
    }

    public function test_resend_reports_a_mail_failure_without_leaking_details(): void
    {
        $this->mock(Dispatcher::class)->shouldReceive('send')->andThrow(new RuntimeException('secret provider detail'));
        $user = $this->user('first@example.test');

        $this->actingAs($user)->postJson('/api/email/verification-notification')
            ->assertServiceUnavailable()
            ->assertExactJson(['message' => 'We could not send the email. Try again later.']);
    }

    public function test_unverified_users_are_refused_every_financial_endpoint(): void
    {
        $unverified = $this->user('first@example.test');

        foreach (['/api/accounts', '/api/categories', '/api/income', '/api/expenses', '/api/transfers', '/api/recurrences', '/api/installments', '/api/cash-flow/movements', '/api/dashboard/summary'] as $path) {
            $this->actingAs($unverified)->getJson($path)->assertForbidden();
        }
        $this->actingAs($unverified)->postJson('/api/accounts', ['name' => 'Wallet', 'opening_balance' => '0.00'])->assertForbidden();
        $this->assertDatabaseEmpty('accounts');
    }

    public function test_a_verified_user_keeps_access_to_the_financial_endpoints(): void
    {
        $this->signIn('verified@example.test');

        $this->getJson('/api/accounts')->assertOk();
    }

    public function test_the_current_user_reports_whether_the_email_is_verified(): void
    {
        $this->actingAs($this->user('first@example.test'))->getJson('/api/user')
            ->assertExactJson(['email' => 'first@example.test', 'email_verified' => false]);
        $this->actingAs($this->user('second@example.test', verified: true))->getJson('/api/user')
            ->assertExactJson(['email' => 'second@example.test', 'email_verified' => true]);
    }

    private function user(string $email, bool $verified = false): User
    {
        $user = User::query()->create(['email' => $email, 'password' => Hash::make('account passphrase')]);
        if ($verified) {
            $user->markEmailAsVerified();
        }

        return $user;
    }

    private function signedLink(User $user): string
    {
        return URL::temporarySignedRoute('verification.verify', now()->addMinutes(60), ['id' => $user->id, 'hash' => sha1($user->email)], absolute: false);
    }
}
