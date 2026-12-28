<?php

namespace Tests\Feature\Identity;

use App\Modules\Identity\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Testing\TestResponse;
use Monolog\Handler\TestHandler;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\UsesBrowserSession;
use Tests\TestCase;

/** Optional profile data (FR-004, PROFILE-001). Only the signed-in user's own row is ever read or changed. */
final class ProfileTest extends TestCase
{
    use RefreshDatabase;
    use UsesBrowserSession;

    private const PASSWORD = 'account passphrase';

    private const PROFILE = [
        'full_name' => 'Maria da Conceição',
        'sex' => 'female',
        'birth_date' => '1990-05-20',
        'city' => 'São Paulo',
        'state' => 'SP',
    ];

    private const EMPTY_PROFILE = ['full_name' => null, 'sex' => null, 'birth_date' => null, 'city' => null, 'state' => null];

    public function test_a_user_without_profile_data_reads_empty_fields_and_keeps_working(): void
    {
        $this->signIn($this->verifiedUser('first@example.test'));

        $this->getJson('/api/profile')->assertOk()
            ->assertExactJson(['data' => ['email' => 'first@example.test', ...self::EMPTY_PROFILE]])
            ->assertHeader('X-Session-Context')
            ->assertHeader('Cache-Control', 'no-store, private');
        $this->getJson('/api/accounts')->assertOk();
    }

    public function test_every_field_can_be_saved_changed_and_cleared(): void
    {
        $user = $this->verifiedUser('first@example.test');
        $this->signIn($user);

        $this->save(self::PROFILE)->assertOk()->assertExactJson(['data' => ['email' => 'first@example.test', ...self::PROFILE]]);
        $this->assertSame(self::PROFILE, $this->stored($user));

        $changed = ['full_name' => 'João', 'sex' => 'male', 'birth_date' => '1985-12-01', 'city' => 'Recife', 'state' => 'Pernambuco'];
        $this->save($changed)->assertOk();
        $this->assertSame($changed, $this->stored($user));
        $this->getJson('/api/profile')->assertExactJson(['data' => ['email' => 'first@example.test', ...$changed]]);

        $this->save(self::EMPTY_PROFILE)->assertOk()->assertExactJson(['data' => ['email' => 'first@example.test', ...self::EMPTY_PROFILE]]);
        $this->assertSame(self::EMPTY_PROFILE, $this->stored($user));
    }

    #[DataProvider('fields')]
    public function test_an_omitted_field_is_unchanged(string $field): void
    {
        $user = $this->verifiedUser('first@example.test', self::PROFILE);
        $this->signIn($user);

        $this->save([$field => null])->assertOk();
        $this->assertSame([...self::PROFILE, $field => null], $this->stored($user));

        $this->save([])->assertOk();
        $this->assertSame([...self::PROFILE, $field => null], $this->stored($user));
    }

    /** @return array<string, array{string}> */
    public static function fields(): array
    {
        return array_combine(array_keys(self::PROFILE), array_map(fn (string $field) => [$field], array_keys(self::PROFILE)));
    }

    public function test_text_is_trimmed_and_a_blank_value_clears_the_field(): void
    {
        $user = $this->verifiedUser('first@example.test', self::PROFILE);
        $this->signIn($user);

        $this->save(['full_name' => "  Ana Souza \n", 'city' => '   ', 'state' => '', 'birth_date' => '', 'sex' => ''])->assertOk();

        $this->assertSame(['full_name' => 'Ana Souza', ...array_diff_key(self::EMPTY_PROFILE, ['full_name' => null])], $this->stored($user));
    }

    #[DataProvider('textFields')]
    public function test_text_accepts_255_characters_after_trimming_and_rejects_256(string $field): void
    {
        $user = $this->verifiedUser('first@example.test');
        $this->signIn($user);
        $longest = str_repeat('é', 255);

        $this->save([$field => "  {$longest}  "])->assertOk();
        $this->assertSame($longest, $this->stored($user)[$field]);

        $this->save([$field => $longest.'é'])->assertUnprocessable()->assertJsonValidationErrors($field);
        $this->assertSame($longest, $this->stored($user)[$field]);
    }

    /** @return array<string, array{string}> */
    public static function textFields(): array
    {
        return ['full name' => ['full_name'], 'city' => ['city'], 'state' => ['state']];
    }

    #[DataProvider('invalidValues')]
    public function test_an_invalid_value_is_rejected_and_nothing_changes(string $field, mixed $value): void
    {
        $user = $this->verifiedUser('first@example.test', self::PROFILE);
        $this->signIn($user);
        $other = $field === 'city' ? 'state' : 'city';

        $this->save([$other => 'Changed', $field => $value])->assertUnprocessable()->assertJsonValidationErrors($field);

        $this->assertSame(self::PROFILE, $this->stored($user));
    }

    /** @return array<string, array{string, mixed}> */
    public static function invalidValues(): array
    {
        return [
            'another sex' => ['sex', 'other'],
            'sex in another case' => ['sex', 'Female'],
            'sex as a number' => ['sex', 1],
            'sex as a list' => ['sex', ['female']],
            'full name as a number' => ['full_name', 10],
            'city as a list' => ['city', ['Recife']],
            'state as a boolean' => ['state', true],
            'a day that does not exist' => ['birth_date', '2001-02-29'],
            'another date format' => ['birth_date', '20/05/1990'],
            'a date with time' => ['birth_date', '1990-05-20 10:00:00'],
            'a relative date' => ['birth_date', 'yesterday'],
            'a date before 1900' => ['birth_date', '1899-12-31'],
        ];
    }

    public function test_the_birth_date_ends_today_in_the_business_time_zone(): void
    {
        // 22:00 on 31 December in America/Sao_Paulo, already 1 January in UTC.
        $this->travelTo('2027-01-01 01:00:00 UTC');
        $user = $this->verifiedUser('first@example.test');
        $this->signIn($user);

        $this->save(['birth_date' => '1900-01-01'])->assertOk();
        $this->save(['birth_date' => '2026-12-31'])->assertOk();
        $this->save(['birth_date' => '2027-01-01'])->assertUnprocessable()->assertJsonValidationErrors('birth_date');

        $this->assertSame('2026-12-31', $this->stored($user)['birth_date']);
    }

    public function test_each_user_reads_and_changes_only_their_own_profile(): void
    {
        $first = $this->verifiedUser('first@example.test', self::PROFILE);
        $second = $this->verifiedUser('second@example.test');

        $this->signIn($second);
        $this->getJson('/api/profile')
            ->assertExactJson(['data' => ['email' => 'second@example.test', ...self::EMPTY_PROFILE]]);

        $this->save(['full_name' => 'Second'])->assertOk();
        $this->assertSame(self::PROFILE, $this->stored($first));
        $this->assertSame([...self::EMPTY_PROFILE, 'full_name' => 'Second'], $this->stored($second));

        $this->signIn($first);
        $this->getJson('/api/profile')
            ->assertExactJson(['data' => ['email' => 'first@example.test', ...self::PROFILE]]);
    }

    public function test_another_users_identifier_cannot_direct_the_change(): void
    {
        $first = $this->verifiedUser('first@example.test', self::PROFILE);
        $second = $this->verifiedUser('second@example.test');
        $this->signIn($second);

        $this->save(['user_id' => $first->id, 'full_name' => 'Taken over'])->assertUnprocessable()->assertJsonValidationErrors('user_id');
        $this->patchJson('/api/profile/'.$first->id, ['full_name' => 'Taken over'])->assertNotFound();
        // `id` is not a profile field, so it is ignored and the change stays on the signed-in user.
        $this->save(['id' => $first->id, 'full_name' => 'Second'])->assertOk()->assertJsonPath('data.email', 'second@example.test');

        $this->assertSame(self::PROFILE, $this->stored($first));
        $this->assertSame('Second', $this->stored($second)['full_name']);
    }

    #[DataProvider('identityFields')]
    public function test_the_sign_in_identity_cannot_be_changed_here(string $field, ?string $value): void
    {
        $user = $this->verifiedUser('first@example.test');
        $this->signIn($user);
        $before = $this->row($user);

        $this->save([$field => $value, 'full_name' => 'Changed'])->assertUnprocessable()->assertJsonValidationErrors($field);

        $this->assertSame($before, $this->row($user));
    }

    /** @return array<string, array{string, ?string}> */
    public static function identityFields(): array
    {
        return [
            'email' => ['email', 'other@example.test'],
            'password' => ['password', 'another passphrase'],
            'verification' => ['email_verified_at', null],
        ];
    }

    public function test_unknown_attributes_are_not_mass_assigned(): void
    {
        $user = $this->verifiedUser('first@example.test');
        $this->signIn($user);

        $this->save(['full_name' => 'Ana', 'remember_token' => 'forged', 'created_at' => '2000-01-01 00:00:00', 'is_admin' => true])->assertOk();

        $row = $this->row($user);
        $this->assertSame('Ana', $row['full_name']);
        $this->assertArrayNotHasKey('is_admin', $row);
        $this->assertNotSame('2000-01-01 00:00:00', $row['created_at']);
        $this->assertNotContains('forged', $row);
    }

    public function test_the_current_user_response_does_not_change(): void
    {
        $this->signIn($this->verifiedUser('first@example.test', self::PROFILE));

        $this->getJson('/api/user')->assertOk()->assertExactJson(['email' => 'first@example.test', 'email_verified' => true]);
    }

    public function test_guests_and_unverified_users_are_refused(): void
    {
        $this->getJson('/api/profile')->assertUnauthorized();
        $this->patchJson('/api/profile', ['full_name' => 'Guest'])->assertUnauthorized();

        $user = User::query()->create(['email' => 'unverified@example.test', 'password' => Hash::make(self::PASSWORD)]);
        $this->signIn($user);

        $this->getJson('/api/profile')->assertForbidden();
        $this->patchJson('/api/profile', ['full_name' => 'Unverified'])->assertForbidden();
        $this->assertSame(self::EMPTY_PROFILE, $this->stored($user));
    }

    public function test_a_write_without_valid_csrf_protection_changes_nothing(): void
    {
        $user = $this->verifiedUser('first@example.test');
        $session = $this->signInBrowser($user, self::PASSWORD);
        $context = $this->readContext();

        $this->withHeader('X-Session-Context', $context)->withoutHeader('X-XSRF-TOKEN')
            ->patchJson('/api/profile', ['full_name' => 'Forged'])->assertStatus(419);
        $this->withHeader('X-XSRF-TOKEN', 'invalid')->patchJson('/api/profile', ['full_name' => 'Forged'])->assertStatus(419);
        $this->assertSame(self::EMPTY_PROFILE, $this->stored($user));

        $this->useBrowserSession($session)->patchJson('/api/profile', ['full_name' => 'Ana'])->assertOk();
        $this->assertSame('Ana', $this->stored($user)['full_name']);
    }

    public function test_a_write_without_the_current_session_context_changes_nothing(): void
    {
        $first = $this->verifiedUser('first@example.test');
        $second = $this->verifiedUser('second@example.test');

        $this->signInBrowser($first, self::PASSWORD);
        $firstContext = $this->readContext();
        $this->signInBrowser($second, self::PASSWORD);

        $this->withoutHeader('X-Session-Context')->patchJson('/api/profile', ['full_name' => 'Stale'])->assertConflict();
        $this->withHeader('X-Session-Context', $firstContext)->patchJson('/api/profile', ['full_name' => 'Stale'])->assertConflict();

        $this->assertSame(self::EMPTY_PROFILE, $this->stored($first));
        $this->assertSame(self::EMPTY_PROFILE, $this->stored($second));
    }

    public function test_profile_values_are_never_logged(): void
    {
        $logs = new TestHandler;
        Log::driver()->getLogger()->setHandlers([$logs]);
        $this->signIn($this->verifiedUser('first@example.test'));

        $this->save(self::PROFILE)->assertOk();
        $this->save([...self::PROFILE, 'birth_date' => '1899-01-01'])->assertUnprocessable();
        $this->assertSame([], $logs->getRecords());

        // A failing write reaches the log. The constraint is rolled back with the test transaction.
        DB::statement("ALTER TABLE users ADD CONSTRAINT profile_test_failure CHECK (city <> 'Hidden city')");
        $this->save(['city' => 'Hidden city', 'full_name' => 'Hidden name'])->assertInternalServerError()->assertExactJson(['message' => 'Server Error']);

        $records = $logs->getRecords();
        $this->assertCount(1, $records);
        $this->assertStringNotContainsString('Hidden', json_encode($records[0]->toArray(), JSON_THROW_ON_ERROR));
    }

    private function signIn(User $user): void
    {
        $this->signInBrowser($user, self::PASSWORD);
    }

    /** @param array<string, mixed> $fields */
    private function save(array $fields): TestResponse
    {
        return $this->withHeader('X-Session-Context', $this->readContext())->patchJson('/api/profile', $fields);
    }

    private function readContext(): string
    {
        return (string) $this->getJson('/api/profile')->assertOk()->headers->get('X-Session-Context');
    }

    /** @param array<string, string> $profile */
    private function verifiedUser(string $email, array $profile = []): User
    {
        $user = User::query()->create(['email' => $email, 'password' => Hash::make(self::PASSWORD), ...$profile]);
        $user->markEmailAsVerified();

        return $user->fresh();
    }

    /** @return array<string, mixed> */
    private function row(User $user): array
    {
        return (array) DB::table('users')->where('id', $user->id)->first();
    }

    /** @return array<string, ?string> */
    private function stored(User $user): array
    {
        return array_replace(self::EMPTY_PROFILE, array_intersect_key($this->row($user), self::EMPTY_PROFILE));
    }
}
