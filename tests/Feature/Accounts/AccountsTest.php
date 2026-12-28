<?php

namespace Tests\Feature\Accounts;

use App\Modules\Accounts\Models\Account;
use App\Modules\Identity\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Hash;
use RuntimeException;
use Tests\Concerns\UsesBrowserSession;
use Tests\TestCase;

final class AccountsTest extends TestCase
{
    use RefreshDatabase, UsesBrowserSession;

    public function test_verified_user_can_create_and_reload_accounts_with_exact_balances(): void
    {
        $user = $this->createUser('verified@example.test');
        $this->signIn($user);

        $this->getJson('/api/accounts')->assertOk()->assertExactJson(['data' => []]);

        $expected = [];
        foreach ([
            ['Wallet', '0.00'],
            ['Checking', '-12.10'],
            ['Savings', '9999999999999.99'],
        ] as [$name, $amount]) {
            $response = $this->postJson('/api/accounts', ['name' => $name, 'opening_balance' => $amount])
                ->assertCreated();

            $data = [
                'id' => $response->json('data.id'),
                'name' => $name,
                'current_balance' => $amount,
                'status' => 'active',
                'can_archive' => false,
                'has_credit_card' => false,
                'card_due_day' => null,
                'card_best_purchase_day' => null,
            ];
            $response->assertExactJson(['data' => $data]);
            $this->assertDatabaseHas('accounts', [
                'id' => $data['id'],
                'user_id' => $user->getKey(),
                'name' => $name,
                'opening_balance' => $amount,
            ]);
            array_unshift($expected, $data);
        }

        $this->getJson('/api/accounts')->assertOk()->assertExactJson(['data' => $expected]);
    }

    public function test_each_user_only_sees_their_accounts_and_cannot_set_the_owner(): void
    {
        $first = $this->createUser('first@example.test');
        $second = $this->createUser('second@example.test');

        $this->signIn($first);
        $firstAccount = $this->postJson('/api/accounts', ['name' => 'First wallet', 'opening_balance' => '12.34'])
            ->assertCreated()->assertJsonPath('data.status', 'active')->json('data');

        $this->signIn($second);
        $this->getJson('/api/accounts')->assertOk()->assertExactJson(['data' => []]);
        $this->postJson('/api/accounts', [
            'name' => 'Injected account',
            'opening_balance' => '56.78',
            'user_id' => $first->getKey(),
        ])->assertUnprocessable()->assertJsonValidationErrors('user_id');
        $secondAccount = $this->postJson('/api/accounts', ['name' => 'Second wallet', 'opening_balance' => '-56.78'])
            ->assertCreated()->assertJsonPath('data.status', 'active')->json('data');
        $this->getJson('/api/accounts')
            ->assertOk()->assertExactJson(['data' => [$secondAccount]]);
        $this->getJson('/api/accounts?user_id='.$first->getKey())
            ->assertOk()->assertExactJson(['data' => [$secondAccount]]);

        $this->signIn($first);
        $this->getJson('/api/accounts')->assertOk()->assertExactJson(['data' => [$firstAccount]]);
        $this->assertDatabaseCount('accounts', 2);
    }

    public function test_invalid_names_or_opening_balances_do_not_create_accounts(): void
    {
        $this->signIn($this->createUser('verified@example.test'));

        $this->postJson('/api/accounts', [])->assertUnprocessable()
            ->assertJsonValidationErrors(['name', 'opening_balance']);

        foreach (['   ', str_repeat('a', 256), ['wallet']] as $name) {
            $this->postJson('/api/accounts', ['name' => $name, 'opening_balance' => '0.00'])
                ->assertUnprocessable()->assertJsonValidationErrors('name');
        }

        foreach (['12.345', '1e2', '12,34', '10000000000000.00', 12.34, [], null] as $amount) {
            $this->postJson('/api/accounts', ['name' => 'Wallet', 'opening_balance' => $amount])
                ->assertUnprocessable()->assertJsonValidationErrors('opening_balance');
        }

        $this->assertDatabaseCount('accounts', 0);
    }

    public function test_guests_and_unverified_users_cannot_list_or_create_accounts(): void
    {
        $payload = ['name' => 'Wallet', 'opening_balance' => '5.00'];

        $this->getJson('/api/accounts')->assertUnauthorized();
        $this->postJson('/api/accounts', $payload)->assertUnauthorized();
        $this->get('/api/accounts')->assertUnauthorized();
        $this->post('/api/accounts', $payload)->assertUnauthorized();

        $this->signIn($this->createUser('unverified@example.test', verified: false));

        $this->getJson('/api/accounts')->assertForbidden();
        $this->postJson('/api/accounts', $payload)->assertForbidden();
        $this->get('/api/accounts')->assertForbidden();
        $this->post('/api/accounts', $payload)->assertForbidden();
        $this->assertDatabaseCount('accounts', 0);
    }

    public function test_failed_insert_does_not_disclose_financial_data(): void
    {
        $this->signIn($this->createUser('verified@example.test'));
        Exceptions::fake();
        config(['app.debug' => true]);
        DB::connection()->beforeExecuting(function (string $sql, array $bindings): void {
            if (str_starts_with($sql, 'insert into "accounts"')) {
                throw new QueryException('pgsql', $sql, $bindings, new RuntimeException('Insert failed.'));
            }
        });

        $this->postJson('/api/accounts', ['name' => 'Private wallet', 'opening_balance' => '1234567.89'])
            ->assertInternalServerError()->assertDontSee('Private wallet')->assertDontSee('1234567.89');
        Exceptions::assertReported(QueryException::class);
        $this->assertDatabaseCount('accounts', 0);
    }

    public function test_owner_can_reload_details_and_update_each_field_independently(): void
    {
        $user = $this->createUser('verified@example.test');
        $this->signIn($user);
        $account = $this->postJson('/api/accounts', ['name' => 'Checking', 'opening_balance' => '123.45'])
            ->assertCreated()->json('data');
        $url = '/api/accounts/'.$account['id'];

        $this->getJson($url)->assertOk()->assertExactJson(['data' => [
            ...$account,
            'opening_balance' => '123.45',
            'opening_balance_editable' => true,
        ]]);

        $this->patchJson($url, ['name' => 'Everyday checking'])->assertOk()->assertExactJson(['data' => [
            ...$account,
            'name' => 'Everyday checking',
            'opening_balance' => '123.45',
            'opening_balance_editable' => true,
        ]]);
        $this->assertDatabaseHas('accounts', [
            'id' => $account['id'],
            'user_id' => $user->getKey(),
            'name' => 'Everyday checking',
            'opening_balance' => '123.45',
        ]);

        foreach (['-9999999999999.99', '0.00'] as $amount) {
            $expected = [
                'id' => $account['id'],
                'name' => 'Everyday checking',
                'current_balance' => $amount,
                'status' => 'active',
                'can_archive' => false,
                'has_credit_card' => false,
                'card_due_day' => null,
                'card_best_purchase_day' => null,
            ];
            $this->patchJson($url, ['opening_balance' => $amount])->assertOk()
                ->assertExactJson(['data' => [...$expected, 'opening_balance' => $amount, 'opening_balance_editable' => true]]);
            $this->getJson($url)->assertOk()
                ->assertExactJson(['data' => [...$expected, 'opening_balance' => $amount, 'opening_balance_editable' => true]]);
            $this->getJson('/api/accounts')->assertOk()->assertExactJson(['data' => [$expected]]);
            $this->assertDatabaseHas('accounts', ['id' => $account['id'], 'opening_balance' => $amount]);
        }
    }

    public function test_invalid_updates_keep_the_saved_name_and_opening_balance(): void
    {
        $user = $this->createUser('verified@example.test');
        $this->signIn($user);
        $account = $this->postJson('/api/accounts', ['name' => 'Wallet', 'opening_balance' => '10.25'])
            ->assertCreated()->json('data');
        $url = '/api/accounts/'.$account['id'];

        foreach ([
            [[], 'name'],
            [['name' => '   ', 'opening_balance' => '0.00'], 'name'],
            [['name' => str_repeat('a', 256)], 'name'],
            [['name' => 'New name', 'opening_balance' => '1.234'], 'opening_balance'],
            [['name' => 'New name', 'opening_balance' => null], 'opening_balance'],
            [['name' => 'New name', 'opening_balance' => 1.23], 'opening_balance'],
            [['name' => 'New name', 'user_id' => $user->getKey()], 'user_id'],
        ] as [$payload, $field]) {
            $this->patchJson($url, $payload)->assertUnprocessable()->assertJsonValidationErrors($field);
        }

        $this->getJson($url)->assertOk()->assertExactJson(['data' => [
            ...$account,
            'opening_balance' => '10.25',
            'opening_balance_editable' => true,
        ]]);
        $this->assertDatabaseHas('accounts', [
            'id' => $account['id'],
            'user_id' => $user->getKey(),
            'name' => 'Wallet',
            'opening_balance' => '10.25',
        ]);
    }

    public function test_each_owner_can_edit_their_account_but_cannot_load_or_edit_the_other_account(): void
    {
        $first = $this->createUser('first@example.test');
        $second = $this->createUser('second@example.test');

        $this->signIn($first);
        $firstId = $this->postJson('/api/accounts', ['name' => 'First wallet', 'opening_balance' => '12.34'])
            ->assertCreated()->json('data.id');

        $this->signIn($second);
        $secondId = $this->postJson('/api/accounts', ['name' => 'Second wallet', 'opening_balance' => '56.78'])
            ->assertCreated()->json('data.id');

        $firstUrl = '/api/accounts/'.$firstId;
        $secondUrl = '/api/accounts/'.$secondId;
        $this->getJson($firstUrl)->assertNotFound()->assertDontSee('First wallet')->assertDontSee('12.34');
        $this->patchJson($firstUrl, ['name' => 'Wrong owner'])->assertNotFound();
        $this->patchJson($firstUrl, ['name' => ''])->assertNotFound();
        $this->patchJson($secondUrl, ['name' => 'Second updated', 'opening_balance' => '1.01'])->assertOk();

        $this->signIn($first);
        $this->getJson($secondUrl)->assertNotFound()->assertDontSee('Second updated')->assertDontSee('1.01');
        $this->patchJson($secondUrl, ['opening_balance' => '99.99'])->assertNotFound();
        $this->getJson($firstUrl)->assertOk()->assertJsonPath('data.name', 'First wallet');
        $this->patchJson($firstUrl, ['name' => 'First updated'])->assertOk();

        $this->assertDatabaseHas('accounts', [
            'id' => $firstId,
            'user_id' => $first->getKey(),
            'name' => 'First updated',
            'opening_balance' => '12.34',
        ]);
        $this->assertDatabaseHas('accounts', [
            'id' => $secondId,
            'user_id' => $second->getKey(),
            'name' => 'Second updated',
            'opening_balance' => '1.01',
        ]);
    }

    public function test_account_detail_and_update_require_a_verified_session(): void
    {
        $url = '/api/accounts/1';
        $payload = ['name' => 'Wallet'];

        $this->get($url)->assertUnauthorized();
        $this->patch($url, $payload)->assertUnauthorized();

        $this->signIn($this->createUser('unverified@example.test', verified: false));

        $this->get($url)->assertForbidden();
        $this->patch($url, $payload)->assertForbidden();
    }

    public function test_each_owner_can_delete_their_own_account_but_cannot_delete_the_other_account(): void
    {
        $first = $this->createUser('first@example.test');
        $second = $this->createUser('second@example.test');

        $this->signIn($first);
        $firstId = $this->postJson('/api/accounts', ['name' => 'First wallet', 'opening_balance' => '12.34'])
            ->assertCreated()->json('data.id');

        $this->signIn($second);
        $secondId = $this->postJson('/api/accounts', ['name' => 'Second wallet', 'opening_balance' => '0.00'])
            ->assertCreated()->json('data.id');

        $firstUrl = '/api/accounts/'.$firstId;
        $secondUrl = '/api/accounts/'.$secondId;
        $this->deleteJson($firstUrl)->assertNotFound()->assertDontSee('First wallet')->assertDontSee('12.34');
        $this->assertDatabaseHas('accounts', ['id' => $firstId, 'user_id' => $first->getKey()]);

        $this->signIn($first);
        $this->deleteJson($secondUrl)->assertNotFound();
        $this->assertDatabaseHas('accounts', ['id' => $secondId, 'user_id' => $second->getKey()]);
        $this->deleteJson($firstUrl)->assertNoContent();
        $this->deleteJson($firstUrl)->assertNotFound();
        $this->getJson('/api/accounts')->assertOk()->assertExactJson(['data' => []]);
        $this->assertDatabaseMissing('accounts', ['id' => $firstId]);

        $this->signIn($second);
        $this->deleteJson($secondUrl)->assertNoContent();
        $this->getJson('/api/accounts')->assertOk()->assertExactJson(['data' => []]);
        $this->assertDatabaseMissing('accounts', ['id' => $secondId]);
    }

    public function test_account_deletion_requires_a_verified_session(): void
    {
        $owner = $this->createUser('unverified@example.test', verified: false);
        $account = new Account(['name' => 'Wallet', 'opening_balance' => '10.25']);
        $account->user_id = $owner->getKey();
        $account->save();
        $url = '/api/accounts/'.$account->getKey();

        $this->delete($url)->assertUnauthorized();

        $this->signIn($owner);
        $this->delete($url)->assertForbidden();
        $this->assertModelExists($account);
    }

    private function signIn(User $user): void
    {
        $this->signInBrowser($user, 'test-only passphrase');

        if ($user->hasVerifiedEmail()) {
            $context = $this->getJson('/api/accounts')->assertOk()->headers->get('X-Session-Context');
            $this->withHeader('X-Session-Context', $context);
        }
    }

    private function createUser(string $email, bool $verified = true): User
    {
        $user = new User(['email' => $email, 'password' => Hash::make('test-only passphrase')]);
        $user->email_verified_at = $verified ? now() : null;
        $user->save();

        return $user;
    }
}
