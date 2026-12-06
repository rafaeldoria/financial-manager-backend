<?php

namespace Tests\Feature\Accounts;

use App\Modules\Accounts\Models\Account;
use App\Modules\Accounts\Models\Transfer;
use App\Modules\Identity\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\Concerns\UsesBrowserSession;
use Tests\TestCase;

final class TransfersTest extends TestCase
{
    use RefreshDatabase, UsesBrowserSession;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now('America/Sao_Paulo')->setDate(2026, 12, 8)->setTime(13, 0));
    }

    public function test_one_transfer_replaces_both_exact_effects_when_corrected_and_removed(): void
    {
        $this->signIn('first@example.test');
        $a = $this->account('20.10');
        $b = $this->account('9999999999999.99');
        $c = $this->account('30.00');
        $d = $this->account('1.00');

        $id = $this->postJson('/api/transfers', $this->fields($a, $b))->assertCreated()
            ->assertJsonPath('data.source_account_id', $a)->assertJsonPath('data.destination_account_id', $b)->json('data.id');
        $url = '/api/transfers/'.$id;
        $this->getJson('/api/transfers')->assertOk()->assertJsonCount(1, 'data.items')->assertJsonPath('data.items.0.id', $id);
        $this->balances([$a => '19.99', $b => '10000000000000.10', $c => '30.00', $d => '1.00']);

        $replacement = [...$this->fields($c, $d, '0.22'), 'operation_date' => '2026-12-07'];
        $this->patchJson($url, $replacement)->assertOk()->assertJsonPath('data.operation_date', '2026-12-07');
        $this->getJson($url)->assertOk()->assertJsonPath('data.id', $id)->assertJsonPath('data.amount', '0.22');
        $this->balances([$a => '20.10', $b => '9999999999999.99', $c => '29.78', $d => '1.22']);

        $this->deleteJson($url)->assertUnprocessable();
        $this->balances([$c => '29.78', $d => '1.22']);
        $this->deleteJson($url, ['confirmed' => true])->assertNoContent();
        $this->getJson($url)->assertNotFound();
        $this->balances([$c => '30.00', $d => '1.00']);
        $this->getJson('/api/transfers')->assertOk()->assertJsonCount(0, 'data.items');
    }

    public function test_confirmations_are_rechecked_and_can_apply_to_both_accounts_in_a_correction(): void
    {
        $this->signIn('first@example.test');
        $a = $this->account('100.00');
        $b = $this->account('20.00');
        $c = $this->account('10.00');
        $d = $this->account('0.00');
        $fields = $this->fields($a, $b, '120.00');

        $this->postJson('/api/transfers', $fields)->assertUnprocessable()
            ->assertJsonPath('resulting_balances.'.$a, '-20.00');
        $this->assertDatabaseCount('transfers', 0);
        $this->patchJson('/api/accounts/'.$a, ['opening_balance' => '90.00'])->assertOk();
        $this->postJson('/api/transfers', [...$fields, 'confirmed_balances' => [$a => '-20.00']])->assertUnprocessable()
            ->assertJsonPath('resulting_balances.'.$a, '-30.00');
        $this->balances([$a => '90.00', $b => '20.00']);
        $id = $this->postJson('/api/transfers', [...$fields, 'confirmed_balances' => [$a => '-30.00']])->assertCreated()->json('data.id');
        $url = '/api/transfers/'.$id;

        $this->postJson('/api/transfers', $this->fields($b, $d, '139.00'))->assertCreated();
        $this->balances([$a => '-30.00', $b => '1.00', $c => '10.00', $d => '139.00']);
        $this->deleteJson($url, ['confirmed' => true])->assertUnprocessable()->assertJsonPath('resulting_balances.'.$b, '-119.00');

        $moved = $this->fields($c, $d, '20.00');
        $this->patchJson($url, $moved)->assertUnprocessable()
            ->assertJsonPath('resulting_balances.'.$b, '-119.00')->assertJsonPath('resulting_balances.'.$c, '-10.00');
        $this->patchJson($url, [...$moved, 'confirmed_balances' => [$b => '-119.00']])->assertUnprocessable();
        $this->balances([$a => '-30.00', $b => '1.00', $c => '10.00', $d => '139.00']);
        $this->patchJson($url, [...$moved, 'confirmed_balances' => [$b => '-119.00', $c => '-10.00']])->assertOk();
        $this->balances([$a => '90.00', $b => '-119.00', $c => '-10.00', $d => '159.00']);
        $this->postJson('/api/transfers', $this->fields($d, $a, '159.00'))->assertCreated();
        $this->deleteJson($url, ['confirmed' => true])->assertUnprocessable()->assertJsonPath('resulting_balances.'.$d, '-20.00');
        $this->deleteJson($url, ['confirmed' => true, 'confirmed_balances' => [$d => '-20.00']])->assertNoContent();
        $this->balances([$a => '249.00', $b => '-119.00', $c => '10.00', $d => '-20.00']);
    }

    public function test_both_users_are_isolated_and_both_account_links_control_lifecycle(): void
    {
        $this->getJson('/api/transfers')->assertUnauthorized();
        $this->signIn('unverified@example.test', false);
        $this->postJson('/api/transfers')->assertForbidden();

        $this->signIn('first@example.test');
        $a = $this->account('0.11');
        $b = $this->account('-0.11');
        $id = $this->postJson('/api/transfers', $this->fields($a, $b))->assertCreated()->json('data.id');
        $url = '/api/transfers/'.$id;

        foreach ([$a, $b] as $account) {
            $accountUrl = '/api/accounts/'.$account;
            $this->deleteJson($accountUrl)->assertUnprocessable();
            $this->patchJson($accountUrl, ['opening_balance' => '10.00'])->assertUnprocessable();
            $this->postJson($accountUrl.'/archive')->assertOk()->assertJsonPath('data.status', 'archived');
        }
        $this->getJson($url)->assertOk();

        $this->signIn('second@example.test');
        $c = $this->account('1.00');
        $d = $this->account('1.00');
        $second = $this->postJson('/api/transfers', $this->fields($c, $d))->assertCreated()->json('data.id');
        $this->getJson('/api/transfers')->assertOk()->assertJsonCount(1, 'data.items')->assertJsonPath('data.items.0.id', $second);
        $this->getJson($url)->assertNotFound();
        $this->patchJson($url, $this->fields($c, $d))->assertNotFound();
        $this->deleteJson($url, ['confirmed' => true])->assertNotFound();
        foreach ([[$a, $d, 'source_account_id'], [$c, $b, 'destination_account_id'], [$c, $c, 'destination_account_id']] as [$source, $destination, $field]) {
            $this->postJson('/api/transfers', $this->fields($source, $destination))->assertUnprocessable()->assertJsonValidationErrors($field);
            $this->patchJson('/api/transfers/'.$second, $this->fields($source, $destination))->assertUnprocessable()->assertJsonValidationErrors($field);
        }
        $this->balances([$c => '0.89', $d => '1.11']);

        $this->signIn('first@example.test');
        $local = $this->account('2.00');
        $this->getJson('/api/transfers/'.$second)->assertNotFound();
        $this->postJson('/api/transfers', $this->fields($a, $local))->assertUnprocessable()->assertJsonValidationErrors('source_account_id');
        $this->postJson('/api/transfers', $this->fields($local, $b))->assertUnprocessable()->assertJsonValidationErrors('destination_account_id');
        $this->deleteJson($url, ['confirmed' => true])->assertUnprocessable()->assertJsonValidationErrors('transfer');
        $this->postJson('/api/accounts/'.$a.'/reactivate')->assertOk();
        $this->patchJson($url, $this->fields($a, $local))->assertUnprocessable()->assertJsonValidationErrors('transfer');
        $this->postJson('/api/accounts/'.$b.'/reactivate')->assertOk();
        $this->patchJson($url, [...$this->fields($a, $local), 'confirmed_balances' => [$b => '-0.11']])->assertOk();
        $this->balances([$a => '0.00', $b => '-0.11', $local => '2.11']);
        $this->patchJson('/api/accounts/'.$b, ['opening_balance' => '0.00'])->assertOk()->assertJsonPath('data.current_balance', '0.00');
    }

    public function test_a_failure_after_each_record_write_rolls_back_both_balance_effects(): void
    {
        $this->signIn('first@example.test');
        $a = $this->account('2.00');
        $b = $this->account('0.00');
        $fields = $this->fields($a, $b);

        $this->failAfter('created');
        $this->postJson('/api/transfers', $fields)->assertInternalServerError();
        $this->balances([$a => '2.00', $b => '0.00']);
        $this->assertDatabaseCount('transfers', 0);
        Event::forget('eloquent.created: '.Transfer::class);

        $id = $this->postJson('/api/transfers', $fields)->assertCreated()->json('data.id');
        $url = '/api/transfers/'.$id;
        $this->failAfter('updated');
        $this->patchJson($url, [...$fields, 'amount' => '1.50'])->assertInternalServerError();
        $this->balances([$a => '1.89', $b => '0.11']);
        $this->getJson($url)->assertOk()->assertJsonPath('data.amount', '0.11');

        $this->failAfter('deleted');
        $this->deleteJson($url, ['confirmed' => true])->assertInternalServerError();
        $this->balances([$a => '1.89', $b => '0.11']);
        $this->getJson($url)->assertOk();
    }

    public function test_balance_uses_the_local_date_after_locking_the_accounts(): void
    {
        $this->signIn('first@example.test');
        $source = $this->account('5.00');
        $destination = $this->account('0.00');
        $categories = $this->getJson('/api/categories')->assertOk()->json('data');
        $food = collect($categories)->firstWhere('name', 'Food')['id'];
        $midnight = now('America/Sao_Paulo')->setTime(0, 0)->addDay();
        $this->travelTo($midnight);
        $this->postJson('/api/expenses', [
            'submission_id' => (string) Str::uuid(),
            'description' => 'Expense recorded just after midnight',
            'category_id' => $food,
            'account_id' => $source,
            'amount' => '4.00',
            'status' => 'paid',
            'expected_date' => '2026-12-09',
            'actual_date' => '2026-12-09',
        ])->assertCreated();

        // Simulate midnight elapsing while this request waits to retrieve the locked rows.
        $this->travelTo($midnight->copy()->subSecond());
        $event = 'eloquent.retrieved: '.Account::class;
        Event::listen($event, fn () => $this->travelTo($midnight));
        try {
            $this->postJson('/api/transfers', $this->fields($source, $destination, '2.00'))->assertUnprocessable()
                ->assertJsonPath('resulting_balances.'.$source, '-1.00');
        } finally {
            Event::forget($event);
        }
        $this->assertDatabaseCount('transfers', 0);
    }

    private function failAfter(string $event): void
    {
        Event::listen("eloquent.{$event}: ".Transfer::class, function (): void {
            throw new RuntimeException('Simulated failure after a transfer write.');
        });
    }

    private function signIn(string $email, bool $verified = true): void
    {
        $user = User::firstOrCreate(['email' => $email], ['password' => Hash::make('browser-password')]);
        if ($verified && ! $user->hasVerifiedEmail()) {
            $user->markEmailAsVerified();
        }
        $this->signInBrowser($user, 'browser-password');
        $context = $this->getJson('/api/accounts')->headers->get('X-Session-Context');
        if ($context !== null) {
            $this->withHeader('X-Session-Context', $context);
        }
    }

    private function account(string $balance): int
    {
        return $this->postJson('/api/accounts', ['name' => 'Wallet', 'opening_balance' => $balance])->assertCreated()->json('data.id');
    }

    private function fields(int $source, int $destination, string $amount = '0.11'): array
    {
        return ['source_account_id' => (string) $source, 'destination_account_id' => (string) $destination, 'amount' => $amount, 'operation_date' => '2026-12-08'];
    }

    private function balances(array $accounts): void
    {
        $list = $this->getJson('/api/accounts')->assertOk()->json('data');
        $balances = array_column($list, 'current_balance', 'id');
        foreach ($accounts as $id => $expected) {
            $this->assertSame($expected, $balances[$id]);
        }
    }
}
