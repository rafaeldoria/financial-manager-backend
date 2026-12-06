<?php

namespace Tests\Feature\Entries;

use App\Modules\Identity\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\Concerns\UsesBrowserSession;
use Tests\TestCase;

final class IncomeTest extends TestCase
{
    use RefreshDatabase, UsesBrowserSession;

    public function test_receipt_corrections_and_deletion_replace_the_exact_balance_effect(): void
    {
        $this->travelTo(now('UTC')->setDate(2026, 12, 5)->setTime(1, 30));
        $this->signIn('owner@example.test');
        $account = $this->account('9999999999999.98');
        $destination = $this->account('0.00');
        $fields = $this->fields($account, $this->category('income'));

        foreach (['2026-12-03' => 'overdue', '2026-12-04' => 'today', '2026-12-05' => 'future'] as $date => $label) {
            $this->postJson('/api/income', [...$fields, 'expected_date' => $date])->assertCreated()->assertJsonPath('data.due', $label);
        }
        $this->balance($account, '9999999999999.98');
        $id = $this->postJson('/api/income', [...$fields, 'category_id' => (string) $fields['category_id']])->assertCreated()->assertJsonPath('data.status', 'pending')->assertJsonPath('data.category_id', $fields['category_id'])->json('data.id');
        $url = '/api/income/'.$id;

        $this->patchJson($url, [...$fields, 'status' => 'received'])->assertUnprocessable()->assertJsonValidationErrors('actual_date');
        $received = [...$fields, 'status' => 'received', 'actual_date' => '2026-12-04'];
        $this->patchJson($url, $received)->assertOk()->assertJsonPath('data.expected_date', '2026-12-05')
            ->assertJsonPath('data.actual_date', '2026-12-04')->assertJsonPath('data.due', null);
        $this->balance($account, '10000000000000.09');

        $moved = [...$received, 'account_id' => $destination, 'amount' => '0.12', 'actual_date' => '2026-12-03'];
        $this->patchJson($url, $moved)->assertOk();
        $this->balance($account, '9999999999999.98');
        $this->balance($destination, '0.12');

        $this->patchJson($url, [...$moved, 'status' => 'pending'])->assertOk()->assertJsonPath('data.actual_date', null);
        $this->balance($destination, '0.00');
        $this->patchJson($url, $moved)->assertOk();
        $this->deleteJson($url)->assertUnprocessable();
        $this->balance($destination, '0.12');
        $this->deleteJson($url, ['confirmed' => true])->assertNoContent();
        $this->getJson($url)->assertNotFound();
        $this->balance($destination, '0.00');

        for ($index = 0; $index < 18; $index++) {
            $this->postJson('/api/income', $fields)->assertCreated();
        }
        $this->getJson('/api/income?page=1')->assertOk()->assertJsonCount(20, 'data.items')->assertJsonPath('data.has_more', true);
        $this->getJson('/api/income?page=2')->assertOk()->assertJsonCount(1, 'data.items')->assertJsonPath('data.has_more', false);
    }

    public function test_ownership_category_validation_and_failed_writes_leave_records_intact(): void
    {
        $this->getJson('/api/income')->assertUnauthorized();
        $this->signIn('unverified@example.test', false);
        $this->getJson('/api/income')->assertForbidden();
        $this->postJson('/api/income')->assertForbidden();

        $this->signIn('first@example.test');
        $firstAccount = $this->account('0.00');
        $firstCategory = $this->category('income');
        $fields = $this->fields($firstAccount, $firstCategory);
        $firstId = $this->postJson('/api/income', $fields)->assertCreated()->json('data.id');

        $this->signIn('second@example.test');
        $secondAccount = $this->account('0.00');
        $secondCategory = $this->category('income');
        $expenseCategory = $this->category('expense');
        $secondFields = $this->fields($secondAccount, $secondCategory);
        $secondId = $this->postJson('/api/income', $secondFields)->assertCreated()->json('data.id');
        $this->getJson('/api/income')->assertOk()->assertJsonCount(1, 'data.items')->assertJsonPath('data.items.0.id', $secondId);
        $this->getJson('/api/income/'.$firstId)->assertNotFound();
        $this->patchJson('/api/income/'.$firstId, [...$secondFields, 'status' => 'pending'])->assertNotFound();
        $this->deleteJson('/api/income/'.$firstId, ['confirmed' => true])->assertNotFound();

        foreach ([
            ['account_id', $firstAccount], ['account_id', 99999], ['account_id', null], ['category_id', $firstCategory],
            ['category_id', $expenseCategory], ['category_id', 99999], ['category_id', null], ['amount', '0.00'],
            ['amount', '1.111'], ['expected_date', '2026-02-30'],
        ] as [$field, $value]) {
            $invalid = [...$secondFields, $field => $value];
            $this->postJson('/api/income', $invalid)->assertUnprocessable()->assertJsonValidationErrors($field);
            $this->patchJson('/api/income/'.$secondId, [...$invalid, 'status' => 'pending'])
                ->assertUnprocessable()->assertJsonValidationErrors($field);
        }

        $this->assertDatabaseCount('entries', 2);
        $this->getJson('/api/income/'.$secondId)->assertOk()->assertJsonPath('data.amount', '0.11');
        $this->signIn('first@example.test');
        $this->getJson('/api/income')->assertOk()->assertJsonCount(1, 'data.items')->assertJsonPath('data.items.0.id', $firstId);
        $this->getJson('/api/income/'.$secondId)->assertNotFound();
    }

    public function test_links_protect_lifecycle_and_removing_the_last_link_restores_opening_balance_editing(): void
    {
        $this->travelTo(now('America/Sao_Paulo')->setDate(2026, 12, 5)->setTime(13, 0));
        $this->signIn('owner@example.test');
        $account = $this->account('-0.11');
        $other = $this->account('0.00');
        $category = $this->category('income');
        $fields = $this->fields($account, $category);
        $accountUrl = '/api/accounts/'.$account;
        $this->postJson('/api/accounts/'.$other.'/archive')->assertUnprocessable();
        $this->postJson($accountUrl.'/reactivate')->assertUnprocessable();

        $pending = $this->postJson('/api/income', $fields)->assertCreated()->json('data.id');
        $paid = $this->postJson('/api/income', [...$fields, 'status' => 'received', 'actual_date' => '2026-12-01'])
            ->assertCreated()->json('data.id');
        $this->getJson($accountUrl)->assertOk()->assertJsonPath('data.opening_balance_editable', false)->assertJsonPath('data.current_balance', '0.00');
        $this->postJson($accountUrl.'/archive')->assertUnprocessable();
        $this->deleteJson($accountUrl)->assertUnprocessable();
        $this->deleteJson('/api/categories/'.$category, ['confirmed' => true])->assertUnprocessable();
        $this->patchJson('/api/categories/'.$category, ['name' => 'Salary renamed'])->assertOk();
        $this->patchJson('/api/categories/'.$category, ['name' => 'Salary renamed', 'type' => 'expense'])->assertUnprocessable();
        $this->patchJson($accountUrl, ['opening_balance' => '1.00'])->assertUnprocessable();
        $this->patchJson($accountUrl, ['name' => 'Renamed'])->assertOk();

        $this->deleteJson('/api/income/'.$pending, ['confirmed' => true])->assertNoContent();
        $this->signIn('second@example.test');
        $this->postJson($accountUrl.'/archive')->assertNotFound();
        $this->postJson($accountUrl.'/reactivate')->assertNotFound();

        $this->signIn('owner@example.test');
        $this->postJson($accountUrl.'/archive')->assertOk()->assertJsonPath('data.status', 'archived');
        $this->getJson('/api/income/'.$paid)->assertOk()->assertJsonPath('data.account_id', $account);
        $this->postJson('/api/income', $fields)->assertUnprocessable()->assertJsonValidationErrors('account_id');
        $this->patchJson('/api/income/'.$paid, [...$fields, 'status' => 'pending', 'account_id' => $other])
            ->assertUnprocessable()->assertJsonValidationErrors('account_id');
        $this->deleteJson('/api/income/'.$paid, ['confirmed' => true])->assertUnprocessable();
        $this->postJson($accountUrl.'/reactivate')->assertOk()->assertJsonPath('data.status', 'active');
        $this->deleteJson('/api/income/'.$paid, ['confirmed' => true])->assertNoContent();
        $this->patchJson($accountUrl, ['opening_balance' => '1.00'])->assertOk()->assertJsonPath('data.current_balance', '1.00');
        $this->deleteJson('/api/categories/'.$category, ['confirmed' => true])->assertNoContent();
        $this->deleteJson($accountUrl)->assertNoContent();
    }

    private function signIn(string $email, bool $verified = true): void
    {
        $user = User::firstOrCreate(['email' => $email], ['password' => Hash::make('browser-password')]);
        if ($verified && ! $user->hasVerifiedEmail()) {
            $user->markEmailAsVerified();
        }

        $this->signInBrowser($user, 'browser-password');
        $sessionContext = $this->getJson('/api/accounts')->headers->get('X-Session-Context');
        if ($sessionContext !== null) {
            $this->withHeader('X-Session-Context', $sessionContext);
        }
    }

    private function account(string $balance): int
    {
        return $this->postJson('/api/accounts', ['name' => 'Wallet', 'opening_balance' => $balance])->assertCreated()->json('data.id');
    }

    private function category(string $type): int
    {
        return $this->postJson('/api/categories', ['name' => 'Category', 'type' => $type])->assertCreated()->json('data.id');
    }

    private function fields(int $account, int $category): array
    {
        return ['description' => 'Monthly income', 'amount' => '0.11', 'expected_date' => '2026-12-05', 'account_id' => $account, 'category_id' => $category];
    }

    private function balance(int $account, string $amount): void
    {
        $this->getJson('/api/accounts/'.$account)->assertOk()->assertJsonPath('data.current_balance', $amount);
    }
}
