<?php

namespace Tests\Feature\Accounts;

use App\Modules\Identity\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Hash;
use RuntimeException;
use Tests\TestCase;

final class AccountsTest extends TestCase
{
    use RefreshDatabase;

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

            $data = ['id' => $response->json('data.id'), 'name' => $name, 'current_balance' => $amount];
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
            ->assertCreated()->json('data');

        $this->signIn($second);
        $this->getJson('/api/accounts')->assertOk()->assertExactJson(['data' => []]);
        $this->postJson('/api/accounts', [
            'name' => 'Injected account',
            'opening_balance' => '56.78',
            'user_id' => $first->getKey(),
        ])->assertUnprocessable()->assertJsonValidationErrors('user_id');
        $secondAccount = $this->postJson('/api/accounts', ['name' => 'Second wallet', 'opening_balance' => '-56.78'])
            ->assertCreated()->json('data');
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
            if (str_starts_with($sql, 'insert into `accounts`')) {
                throw new QueryException('mysql', $sql, $bindings, new RuntimeException('Insert failed.'));
            }
        });

        $this->postJson('/api/accounts', ['name' => 'Private wallet', 'opening_balance' => '1234567.89'])
            ->assertInternalServerError()->assertDontSee('Private wallet')->assertDontSee('1234567.89');
        Exceptions::assertReported(fn (RuntimeException $exception) => $exception->getMessage() === 'Unable to create the financial account.'
            && $exception->getPrevious() === null);
        $this->assertDatabaseCount('accounts', 0);
    }

    private function signIn(User $user): void
    {
        Auth::forgetGuards();
        $this->actingAs($user, 'web');
    }

    private function createUser(string $email, bool $verified = true): User
    {
        $user = new User(['email' => $email, 'password' => Hash::make('test-only passphrase')]);
        $user->email_verified_at = $verified ? now() : null;
        $user->save();

        return $user;
    }
}
