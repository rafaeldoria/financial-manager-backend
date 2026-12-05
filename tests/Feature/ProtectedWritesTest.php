<?php

namespace Tests\Feature;

use App\Modules\Identity\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\UsesBrowserSession;
use Tests\TestCase;

final class ProtectedWritesTest extends TestCase
{
    use RefreshDatabase, UsesBrowserSession;

    private const PASSWORD = 'test-only passphrase';

    /** @param array<string, string|bool> $payload */
    #[DataProvider('writes')]
    public function test_invalid_csrf_cannot_change_data(string $table, string $method, array $payload): void
    {
        $owner = $this->createVerifiedUser('owner@example.test');
        $id = $this->createRecord($table, $owner);
        $session = $this->signInBrowser($owner, self::PASSWORD);
        $context = $this->readContext($table);
        $before = $this->snapshot($table);
        $url = $this->writeUrl($table, $method, $id);

        $this->withHeader('X-Session-Context', $context)
            ->withoutHeader('X-XSRF-TOKEN')->json($method, $url, $payload)->assertStatus(419);
        $this->assertSame($before, $this->snapshot($table));

        $this->withHeader('X-XSRF-TOKEN', 'invalid')->json($method, $url, $payload)->assertStatus(419);
        $this->assertSame($before, $this->snapshot($table));

        $this->useBrowserSession($session)->json($method, $url, $payload)->assertSuccessful();
        $this->assertNotSame($before, $this->snapshot($table));
    }

    /** @param array<string, string|bool> $payload */
    #[DataProvider('writes')]
    public function test_a_write_from_a_previous_session_is_rejected(string $table, string $method, array $payload): void
    {
        $first = $this->createVerifiedUser('first@example.test');
        $second = $this->createVerifiedUser('second@example.test');
        $firstId = $this->createRecord($table, $first);
        $secondId = $this->createRecord($table, $second);

        $this->signInBrowser($first, self::PASSWORD);
        $firstContext = $this->readContext($table);

        $this->signInBrowser($second, self::PASSWORD);
        $secondContext = $this->readContext($table);
        $this->assertNotSame($firstContext, $secondContext);
        $before = $this->snapshot($table);

        $this->withoutHeader('X-Session-Context')
            ->json($method, $this->writeUrl($table, $method, $secondId), $payload)->assertConflict();
        $this->assertSame($before, $this->snapshot($table));

        $this->withHeader('X-Session-Context', $firstContext)
            ->json($method, $this->writeUrl($table, $method, $secondId), $payload)->assertConflict();
        $this->assertSame($before, $this->snapshot($table));

        if ($method !== 'POST') {
            $this->withHeader('X-Session-Context', $secondContext)
                ->json($method, $this->writeUrl($table, $method, $firstId), $payload)->assertNotFound();
            $this->assertSame($before, $this->snapshot($table));
        }
    }

    /** @return array<string, array{string, string, array<string, string|bool>}> */
    public static function writes(): array
    {
        return [
            'create an account' => ['accounts', 'POST', ['name' => 'New account', 'opening_balance' => '12.34']],
            'edit an account' => ['accounts', 'PATCH', ['name' => 'Renamed account']],
            'delete an account' => ['accounts', 'DELETE', []],
            'create a category' => ['categories', 'POST', ['name' => 'New category', 'type' => 'income']],
            'rename a category' => ['categories', 'PATCH', ['name' => 'Renamed category']],
            'delete a category' => ['categories', 'DELETE', ['confirmed' => true]],
        ];
    }

    private function createVerifiedUser(string $email): User
    {
        $user = new User(['email' => $email, 'password' => Hash::make(self::PASSWORD)]);
        $user->email_verified_at = now();
        $user->save();

        return $user;
    }

    private function createRecord(string $table, User $owner): int
    {
        return DB::table($table)->insertGetId([
            'user_id' => $owner->getKey(),
            'name' => 'Existing record',
            ...($table === 'accounts' ? ['opening_balance' => '12.34'] : ['type' => 'income']),
        ]);
    }

    private function readContext(string $table): string
    {
        $response = $this->getJson('/api/'.$table)->assertOk()->assertHeader('X-Session-Context');

        return (string) $response->headers->get('X-Session-Context');
    }

    private function writeUrl(string $table, string $method, int $id): string
    {
        return '/api/'.$table.($method === 'POST' ? '' : '/'.$id);
    }

    private function snapshot(string $table): string
    {
        return DB::table($table)->orderBy('id')->get()->toJson();
    }
}
