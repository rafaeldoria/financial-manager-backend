<?php

namespace Tests\Feature\Reporting;

use App\Modules\Identity\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\Concerns\UsesBrowserSession;
use Tests\TestCase;

final class CashFlowTest extends TestCase
{
    use RefreshDatabase, UsesBrowserSession;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now('America/Sao_Paulo')->setDate(2026, 6, 15)->setTime(13, 0));
    }

    public function test_monthly_list_places_each_movement_once_by_its_applicable_date(): void
    {
        $this->travelTo(now('America/Sao_Paulo')->setDate(2026, 7, 1)->setTime(13, 0));
        $this->signIn('first@example.test');
        $wallet = $this->account('100.00');
        $other = $this->account('0.00');
        $expense = $this->category('expense');
        $income = $this->category('income');

        $id = $this->entry('expenses', $wallet, $expense, '10.00', '2026-05-31');
        $this->transfer($wallet, $other, '5.00', '2026-06-30');
        $this->entry('income', $wallet, $income, '0.10', '2026-06-02', '2026-06-02');
        $this->entry('expenses', $wallet, $expense, '7.00', '2026-06-14');
        $this->entry('expenses', $wallet, $expense, '7.00', '2026-07-01');
        $this->entry('expenses', $wallet, $expense, '7.00', '2026-07-02');

        $this->getJson('/api/cash-flow/movements?month=2026-05')->assertOk()->assertJsonCount(1, 'data.items')
            ->assertJsonPath('data.items.0.id', $id)->assertJsonPath('data.items.0.due', 'overdue')->assertJsonPath('data.items.0.actual_date', null);

        $pay = ['description' => 'Bill', 'amount' => '10.00', 'expected_date' => '2026-05-31', 'account_id' => $wallet, 'category_id' => $expense, 'status' => 'paid', 'actual_date' => '2026-06-03'];
        $this->patchJson('/api/expenses/'.$id, $pay)->assertOk();
        $this->getJson('/api/cash-flow/movements?month=2026-05')->assertOk()->assertJsonCount(0, 'data.items');
        $june = $this->getJson('/api/cash-flow/movements?month=2026-06')->assertOk()->assertJsonCount(4, 'data.items');
        $june->assertJsonPath('data.items.0.date', '2026-06-02')->assertJsonPath('data.items.1.id', $id)
            ->assertJsonPath('data.items.1.expected_date', '2026-05-31')->assertJsonPath('data.items.1.actual_date', '2026-06-03')
            ->assertJsonPath('data.items.1.due', null)->assertJsonPath('data.items.1.category_name', 'Category')
            ->assertJsonPath('data.items.2.due', 'overdue');
        $transfer = $june->json('data.items.3');
        $this->assertSame(['transfer', '5.00', 'Wallet', 'Wallet'], [$transfer['kind'], $transfer['amount'], $transfer['source_account']['name'], $transfer['destination_account']['name']]);
        $july = $this->getJson('/api/cash-flow/movements?month=2026-07')->assertOk()->assertJsonCount(2, 'data.items');
        $this->assertSame(['today', 'future'], array_column($july->json('data.items'), 'due'));
        $this->getJson('/api/cash-flow/movements')->assertOk()->assertJsonPath('data.month', '2026-07');
        $this->getJson('/api/cash-flow/movements?month=2026-13')->assertUnprocessable();
    }

    public function test_pages_are_stable_archived_history_stays_and_other_users_are_isolated(): void
    {
        $this->signIn('first@example.test');
        $wallet = $this->account('0.00');
        $archived = $this->account('0.00');
        $expense = $this->category('expense');
        $income = $this->category('income');
        $this->entry('income', $archived, $income, '5.00', '2026-06-10', '2026-06-10');
        $this->entry('expenses', $archived, $expense, '5.00', '2026-06-11', '2026-06-11');
        $this->postJson('/api/accounts/'.$archived.'/archive')->assertOk();
        for ($day = 1; $day <= 23; $day++) {
            $this->entry('expenses', $wallet, $expense, '1.00', '2026-06-'.sprintf('%02d', $day));
        }

        $first = $this->getJson('/api/cash-flow/movements?month=2026-06&page=1')->assertOk()->assertJsonCount(20, 'data.items')->assertJsonPath('data.has_more', true);
        $second = $this->getJson('/api/cash-flow/movements?month=2026-06&page=2')->assertOk()->assertJsonCount(5, 'data.items')->assertJsonPath('data.has_more', false);
        $ids = array_column([...$first->json('data.items'), ...$second->json('data.items')], 'id');
        $this->assertCount(25, array_unique($ids));
        $this->assertCount(2, array_filter([...$first->json('data.items'), ...$second->json('data.items')], fn (array $item): bool => $item['account']['archived']));

        $this->signIn('second@example.test');
        $this->getJson('/api/cash-flow/movements?month=2026-06')->assertOk()->assertJsonCount(0, 'data.items');
    }

    public function test_summary_reconciles_balances_totals_and_overdue_with_exact_cents(): void
    {
        $this->travelTo(now('America/Sao_Paulo')->setDate(2026, 4, 1)->setTime(13, 0));
        $this->signIn('first@example.test');
        $wallet = $this->account('100.00');
        $other = $this->account('0.00');
        $this->travelTo(now('America/Sao_Paulo')->setDate(2026, 6, 15)->setTime(13, 0));
        $expense = $this->category('expense');
        $income = $this->category('income');

        $this->entry('income', $wallet, $income, '50.00', '2026-05-10', '2026-05-10');
        $this->entry('expenses', $wallet, $expense, '20.00', '2026-05-20', '2026-05-20');
        $this->entry('expenses', $wallet, $expense, '8.00', '2026-05-25');
        $this->entry('income', $wallet, $income, '0.10', '2026-06-01', '2026-06-01');
        $this->entry('income', $wallet, $income, '0.20', '2026-06-02', '2026-06-02');
        $this->entry('expenses', $wallet, $expense, '0.10', '2026-06-03', '2026-06-03');
        $this->entry('income', $wallet, $income, '30.00', '2026-06-30');
        $this->entry('expenses', $wallet, $expense, '12.50', '2026-06-20');
        $this->entry('income', $wallet, $income, '999.00', '2026-07-01');
        $this->transfer($wallet, $other, '40.00', '2026-06-05');

        $this->getJson('/api/cash-flow/summary?month=2026-06')->assertOk()->assertJsonPath('data', [
            'month' => '2026-06',
            'opening_balance' => '130.00',
            'accounts_created_opening_balance' => '0.00',
            'completed_income' => '0.30',
            'completed_expense' => '0.10',
            'pending_income' => '30.00',
            'pending_expense' => '12.50',
            'overdue_income' => '0.00',
            'overdue_expense' => '8.00',
            'current_balance' => '130.20',
            'projected_balance' => '139.70',
        ]);
        $this->getJson('/api/cash-flow/summary?month=2026-05')->assertOk()
            ->assertJsonPath('data.opening_balance', '100.00')->assertJsonPath('data.accounts_created_opening_balance', '0.00')
            ->assertJsonPath('data.projected_balance', '122.00');

        $this->account('25.00');
        $this->getJson('/api/cash-flow/summary?month=2026-06')->assertOk()
            ->assertJsonPath('data.opening_balance', '130.00')->assertJsonPath('data.accounts_created_opening_balance', '25.00')
            ->assertJsonPath('data.current_balance', '155.20')->assertJsonPath('data.projected_balance', '164.70');
        $this->getJson('/api/cash-flow/summary?month=2026-07')->assertOk()
            ->assertJsonPath('data.opening_balance', '155.20')->assertJsonPath('data.accounts_created_opening_balance', '0.00');

        $this->signIn('second@example.test');
        $this->account('1.00');
        $this->getJson('/api/cash-flow/summary?month=2026-06')->assertOk()
            ->assertJsonPath('data.opening_balance', '0.00')->assertJsonPath('data.accounts_created_opening_balance', '1.00')
            ->assertJsonPath('data.overdue_expense', '0.00')->assertJsonPath('data.projected_balance', '1.00');
    }

    public function test_projection_carries_open_entries_forward_without_counting_any_movement_twice(): void
    {
        $this->signIn('first@example.test');
        $wallet = $this->account('10.00');
        $expense = $this->category('expense');
        $income = $this->category('income');
        $open = $this->entry('expenses', $wallet, $expense, '4.00', '2026-05-31');
        $this->entry('income', $wallet, $income, '6.00', '2026-06-30');
        $this->entry('income', $wallet, $income, '100.00', '2026-07-01');

        $june = $this->getJson('/api/cash-flow/summary?month=2026-06')->assertOk()->assertJsonPath('data.projected_balance', '12.00')->json('data');
        $this->assertSame($june, $this->getJson('/api/cash-flow/summary?month=2026-06')->json('data'));
        $this->getJson('/api/cash-flow/movements?month=2026-06')->assertJsonCount(1, 'data.items');

        $pay = ['description' => 'Bill', 'amount' => '4.00', 'expected_date' => '2026-05-31', 'account_id' => $wallet, 'category_id' => $expense, 'status' => 'paid', 'actual_date' => '2026-06-02'];
        $this->patchJson('/api/expenses/'.$open, $pay)->assertOk();
        $this->getJson('/api/cash-flow/summary?month=2026-06')->assertOk()
            ->assertJsonPath('data.projected_balance', '12.00')->assertJsonPath('data.current_balance', '6.00')->assertJsonPath('data.overdue_expense', '0.00');
    }

    public function test_access_requires_a_verified_session(): void
    {
        $this->getJson('/api/cash-flow/summary')->assertUnauthorized();
        $this->signIn('unverified@example.test', false);
        $this->getJson('/api/cash-flow/movements')->assertForbidden();
    }

    public function test_prepared_recurrences_and_installments_feed_list_and_projection_once(): void
    {
        $this->signIn('first@example.test');
        $wallet = $this->account('1000.00');
        $category = $this->category('expense');
        $this->postJson('/api/recurrences', ['account_id' => $wallet, 'category_id' => $category, 'type' => 'expense', 'frequency' => 'monthly',
            'start_date' => '2026-05-31', 'amount' => '10.00', 'description' => 'Rent'])->assertCreated();
        $this->postJson('/api/installments', ['account_id' => $wallet, 'category_id' => $category, 'total_amount' => '100.00', 'installment_count' => 3,
            'first_date' => '2026-06-20', 'description' => 'Phone', 'submission_id' => (string) Str::uuid()])->assertCreated();

        $this->getJson('/api/cash-flow/movements?month=2026-07')->assertOk()->assertJsonCount(1, 'data.items');
        $this->getJson('/api/cash-flow/summary?month=2026-07')->assertOk()->assertJsonPath('data.projected_balance', '933.33');
        $this->assertDatabaseCount('entries', 3);

        foreach ([1, 2] as $_) {
            $this->postJson('/api/cash-flow/prepare', ['month' => '2026-07'])->assertOk()->assertJsonPath('data.prepared_through', '2026-07-31');
        }
        $this->assertDatabaseCount('entries', 6);
        $this->getJson('/api/cash-flow/movements?month=2026-07')->assertOk()->assertJsonCount(2, 'data.items');
        $this->getJson('/api/cash-flow/summary?month=2026-07')->assertOk()->assertJsonPath('data.projected_balance', '903.33');

        $rent = collect($this->getJson('/api/cash-flow/movements?month=2026-07')->json('data.items'))->firstWhere('description', 'Rent');
        $this->deleteJson('/api/expenses/'.$rent['id'], ['confirmed' => true])->assertNoContent();
        $this->postJson('/api/cash-flow/prepare', ['month' => '2026-07'])->assertOk();
        $this->assertDatabaseCount('entries', 5);
        $this->getJson('/api/cash-flow/summary?month=2026-07')->assertOk()->assertJsonPath('data.projected_balance', '913.33');

        $this->postJson('/api/cash-flow/prepare', ['month' => 'x'])->assertUnprocessable();
        $this->postJson('/api/cash-flow/prepare', ['month' => '9999-12'])->assertUnprocessable();
    }

    public function test_preparation_is_scoped_to_the_owner(): void
    {
        $this->signIn('first@example.test');
        $wallet = $this->account('0.00');
        $category = $this->category('income');
        $this->postJson('/api/recurrences', ['account_id' => $wallet, 'category_id' => $category, 'type' => 'income', 'frequency' => 'monthly',
            'start_date' => '2026-06-01', 'amount' => '5.00', 'description' => 'Pay'])->assertCreated();

        $this->app['auth']->forgetGuards();
        $this->signIn('second@example.test');
        $this->postJson('/api/cash-flow/prepare', ['month' => '2026-08'])->assertOk();
        $this->assertDatabaseCount('entries', 0);
        $this->getJson('/api/cash-flow/summary?month=2026-08')->assertOk()->assertJsonPath('data.projected_balance', '0.00');
    }

    public function test_filters_combine_with_the_month_and_only_the_account_scopes_balances(): void
    {
        $this->signIn('first@example.test');
        $wallet = $this->account('100.00');
        $bank = $this->account('50.00');
        $expense = $this->category('expense');
        $other = $this->postJson('/api/categories', ['name' => 'Other', 'type' => 'expense'])->assertCreated()->json('data.id');
        $this->entry('expenses', $wallet, $expense, '10.00', '2026-06-10');
        $fields = ['description' => '50% Café_deal', 'amount' => '5.00', 'expected_date' => '2026-06-11', 'account_id' => $bank, 'category_id' => $other, 'submission_id' => (string) Str::uuid()];
        $this->postJson('/api/expenses', $fields)->assertCreated();
        $this->transfer($wallet, $bank, '20.00', '2026-06-12');
        $base = '/api/cash-flow/movements?month=2026-06';
        $unfiltered = $this->getJson('/api/cash-flow/summary?month=2026-06')->assertOk()->json('data');

        $this->getJson($base)->assertJsonCount(3, 'data.items');
        $this->getJson($base.'&account_id='.$wallet)->assertJsonCount(2, 'data.items');
        $directions = array_column(array_filter($this->getJson($base.'&account_id='.$bank)->json('data.items'), fn ($i) => $i['kind'] === 'transfer'), 'direction');
        $this->assertSame(['in'], array_values($directions));
        $this->getJson($base.'&category_id='.$other)->assertJsonCount(1, 'data.items')->assertJsonPath('data.subtotals.expense', '5.00');
        $this->getJson($base.'&type=transfer')->assertJsonCount(1, 'data.items');
        $this->getJson($base.'&type=expense')->assertJsonCount(2, 'data.items');
        $this->getJson($base.'&type=all')->assertJsonCount(3, 'data.items');
        $this->getJson($base.'&search=cafe')->assertJsonCount(1, 'data.items');
        $this->getJson($base.'&search='.urlencode('50%'))->assertJsonCount(1, 'data.items');
        $this->getJson($base.'&search='.urlencode('%'))->assertJsonCount(1, 'data.items');
        $this->getJson($base.'&search='.urlencode('_'))->assertJsonCount(1, 'data.items');
        $this->getJson($base.'&search='.urlencode('0_C'))->assertJsonCount(0, 'data.items');
        $this->getJson($base.'&search=Entr')->assertJsonCount(1, 'data.items');

        $filtered = $this->getJson('/api/cash-flow/summary?month=2026-06&type=income&search=zzz&category_id='.$other)->assertOk()->json('data');
        $this->assertSame($unfiltered, $filtered);
        $wallet = $this->getJson('/api/cash-flow/summary?month=2026-06&account_id='.$wallet)->assertOk();
        $wallet->assertJsonPath('data.accounts_created_opening_balance', '100.00')->assertJsonPath('data.projected_balance', '70.00')->assertJsonPath('data.current_balance', '80.00');
        $this->getJson('/api/cash-flow/summary?month=2026-06&account_id='.$bank)->assertOk()->assertJsonPath('data.projected_balance', '65.00');
    }

    public function test_foreign_filters_are_rejected(): void
    {
        $this->signIn('first@example.test');
        $account = $this->account('0.00');
        $category = $this->category('expense');
        $this->app['auth']->forgetGuards();
        $this->signIn('second@example.test');
        $this->getJson('/api/cash-flow/movements?account_id='.$account)->assertUnprocessable()->assertJsonValidationErrors('account_id');
        $this->getJson('/api/cash-flow/summary?account_id='.$account)->assertUnprocessable();
        $this->getJson('/api/cash-flow/movements?category_id='.$category)->assertUnprocessable()->assertJsonValidationErrors('category_id');
        $this->getJson('/api/cash-flow/movements?type=bad')->assertUnprocessable();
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

    private function category(string $type): int
    {
        return $this->postJson('/api/categories', ['name' => 'Category', 'type' => $type])->assertCreated()->json('data.id');
    }

    private function entry(string $path, int $account, int $category, string $amount, string $expected, ?string $actual = null): int
    {
        $fields = ['description' => 'Entry', 'amount' => $amount, 'expected_date' => $expected, 'account_id' => $account, 'category_id' => $category];
        if ($actual !== null) {
            $fields += ['status' => $path === 'income' ? 'received' : 'paid', 'actual_date' => $actual];
        }

        if ($path === 'expenses') {
            $fields['submission_id'] = (string) Str::uuid();
        }

        return $this->postJson('/api/'.$path, $fields)->assertCreated()->json('data.id');
    }

    private function transfer(int $source, int $destination, string $amount, string $date): void
    {
        $this->postJson('/api/transfers', ['source_account_id' => (string) $source, 'destination_account_id' => (string) $destination, 'amount' => $amount, 'operation_date' => $date])->assertCreated();
    }
}
