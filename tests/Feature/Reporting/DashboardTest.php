<?php

namespace Tests\Feature\Reporting;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Concerns\CreatesReportingData;
use Tests\Concerns\UsesBrowserSession;
use Tests\TestCase;

final class DashboardTest extends TestCase
{
    use CreatesReportingData, RefreshDatabase, UsesBrowserSession;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now('America/Sao_Paulo')->setDate(2026, 6, 15)->setTime(13, 0));
    }

    public function test_summary_matches_cash_flow_and_excludes_transfers_pending_and_opening_balances(): void
    {
        $this->signIn('first@example.test');
        $wallet = $this->account('100.00');
        $other = $this->account('50.00');
        $expense = $this->category('expense');
        $income = $this->category('income');
        $this->entry('income', $wallet, $income, '0.10', '2026-06-01', '2026-06-01');
        $this->entry('income', $wallet, $income, '0.20', '2026-06-02', '2026-06-02');
        $this->entry('expenses', $wallet, $expense, '0.50', '2026-06-03', '2026-06-03');
        $this->entry('income', $wallet, $income, '999.00', '2026-06-20');
        $this->entry('expenses', $wallet, $expense, '12.50', '2026-06-10');
        $this->entry('income', $wallet, $income, '70.00', '2026-05-31', '2026-05-31');
        $this->transfer($wallet, $other, '40.00', '2026-06-05');

        $summary = $this->getJson('/api/dashboard/summary')->assertOk()->assertJsonPath('data.month', '2026-06')
            ->assertJsonPath('data.income', '0.30')->assertJsonPath('data.expense', '0.50')->assertJsonPath('data.result', '-0.20')
            ->json('data');
        $cashFlow = $this->getJson('/api/cash-flow/summary?month=2026-06')->assertOk()->json('data');
        $this->assertSame([$cashFlow['current_balance'], $cashFlow['projected_balance']], [$summary['current_balance'], $summary['projected_balance']]);
        $this->assertSame('219.80', $summary['current_balance']);
    }

    public function test_comparison_returns_six_months_with_zero_months_and_matches_the_summary(): void
    {
        $this->travelTo(now('America/Sao_Paulo')->setDate(2026, 1, 1)->setTime(13, 0));
        $this->signIn('first@example.test');
        $wallet = $this->account('10.00');
        $expense = $this->category('expense');
        $income = $this->category('income');
        $this->travelTo(now('America/Sao_Paulo')->setDate(2026, 6, 15)->setTime(13, 0));
        $this->entry('income', $wallet, $income, '5.00', '2026-01-31', '2026-01-31');
        $this->entry('income', $wallet, $income, '1.10', '2026-02-01', '2026-02-01');
        $this->entry('expenses', $wallet, $expense, '3.05', '2026-02-10', '2026-02-10');
        $this->entry('expenses', $wallet, $expense, '2.00', '2026-02-12');
        $this->entry('expenses', $wallet, $expense, '9.00', '2026-06-15', '2026-06-15');
        $this->entry('income', $wallet, $income, '4.00', '2026-07-01');
        $this->account('500.00');

        $data = $this->getJson('/api/dashboard/comparison')->assertOk()->assertJsonPath('data.from', '2026-01')->assertJsonPath('data.to', '2026-06')
            ->assertJsonCount(6, 'data.months')->json('data.months');
        $this->assertSame(['2026-01', '2026-02', '2026-03', '2026-04', '2026-05', '2026-06'], array_column($data, 'month'));
        $this->assertSame(['5.00', '1.10', '0.00', '0.00', '0.00', '0.00'], array_column($data, 'income'));
        $this->assertSame(['0.00', '3.05', '0.00', '0.00', '0.00', '9.00'], array_column($data, 'expense'));
        $this->assertSame(['5.00', '-1.95', '0.00', '0.00', '0.00', '-9.00'], array_column($data, 'result'));

        $june = $this->getJson('/api/dashboard/summary')->json('data');
        $this->assertSame([$june['income'], $june['expense'], $june['result']], [$data[5]['income'], $data[5]['expense'], $data[5]['result']]);
    }

    public function test_categories_sum_to_the_expense_total_with_half_up_shares(): void
    {
        $this->travelTo(now('America/Sao_Paulo')->setDate(2026, 5, 1)->setTime(13, 0));
        $this->signIn('first@example.test');
        $wallet = $this->account('100.00');
        $this->travelTo(now('America/Sao_Paulo')->setDate(2026, 6, 15)->setTime(13, 0));
        $food = $this->category('expense', 'Food');
        $home = $this->category('expense', 'Home');
        $fun = $this->category('expense', 'Fun');
        $income = $this->category('income');
        $this->entry('expenses', $wallet, $food, '1.00', '2026-06-01', '2026-06-01');
        $this->entry('expenses', $wallet, $food, '1.00', '2026-06-02', '2026-06-02');
        $this->entry('expenses', $wallet, $home, '1.00', '2026-06-03', '2026-06-03');
        $this->entry('expenses', $wallet, $fun, '4.00', '2026-06-04');
        $this->entry('expenses', $wallet, $fun, '4.00', '2026-05-31', '2026-05-31');
        $this->entry('income', $wallet, $income, '8.00', '2026-06-05', '2026-06-05');

        $data = $this->getJson('/api/dashboard/categories')->assertOk()->assertJsonPath('data.total', '3.00')->json('data');
        $this->assertSame(['Food', 'Home'], array_column($data['categories'], 'name'));
        $this->assertSame(['2.00', '1.00'], array_column($data['categories'], 'total'));
        $this->assertSame(['66.67', '33.33'], array_column($data['categories'], 'share'));
        $this->assertSame($data['total'], $this->getJson('/api/dashboard/summary')->json('data.expense'));
    }

    public function test_projected_balance_includes_prepared_recurrences_and_installments(): void
    {
        $this->travelTo(now('America/Sao_Paulo')->setDate(2026, 5, 1)->setTime(13, 0));
        $this->signIn('first@example.test');
        $wallet = $this->account('1000.00');
        $category = $this->category('expense');
        $this->travelTo(now('America/Sao_Paulo')->setDate(2026, 6, 15)->setTime(13, 0));
        $this->postJson('/api/recurrences', ['account_id' => $wallet, 'category_id' => $category, 'type' => 'expense', 'frequency' => 'monthly',
            'start_date' => '2026-05-31', 'amount' => '10.00', 'description' => 'Rent'])->assertCreated();
        $this->postJson('/api/installments', ['account_id' => $wallet, 'category_id' => $category, 'total_amount' => '100.00', 'installment_count' => 3,
            'first_date' => '2026-06-20', 'description' => 'Phone', 'submission_id' => (string) Str::uuid()])->assertCreated();

        $this->postJson('/api/cash-flow/prepare', ['month' => '2026-06'])->assertOk();
        $cashFlow = $this->getJson('/api/cash-flow/summary?month=2026-06')->assertOk()->json('data.projected_balance');
        $this->getJson('/api/dashboard/summary')->assertOk()->assertJsonPath('data.projected_balance', $cashFlow);
        $this->assertNotSame('1000.00', $cashFlow);
    }

    public function test_empty_period_has_no_categories_or_shares(): void
    {
        $this->signIn('first@example.test');
        $this->getJson('/api/dashboard/categories')->assertOk()->assertExactJson(['data' => ['month' => '2026-06', 'total' => '0.00', 'categories' => []]]);
        $this->getJson('/api/dashboard/summary')->assertOk()->assertJsonPath('data.result', '0.00');
    }

    public function test_other_users_never_change_any_figure_and_access_is_guarded(): void
    {
        $this->signIn('first@example.test');
        $wallet = $this->account('10.00');
        $this->entry('expenses', $wallet, $this->category('expense'), '1.00', '2026-06-01', '2026-06-01');
        $before = [];
        foreach (['summary', 'comparison', 'categories'] as $name) {
            $before[$name] = $this->getJson('/api/dashboard/'.$name)->assertOk()->json();
        }

        $this->signIn('second@example.test');
        $wallet = $this->account('900.00');
        $this->entry('expenses', $wallet, $this->category('expense', 'Other'), '77.00', '2026-06-01', '2026-06-01');
        $this->entry('income', $wallet, $this->category('income'), '88.00', '2026-06-02', '2026-06-02');
        $this->getJson('/api/dashboard/summary')->assertOk()->assertJsonPath('data.expense', '77.00')->assertJsonPath('data.income', '88.00');
        $this->getJson('/api/dashboard/categories')->assertOk()->assertJsonCount(1, 'data.categories')->assertJsonPath('data.categories.0.name', 'Other');

        $this->signIn('first@example.test');
        foreach ($before as $name => $response) {
            $this->assertSame($response, $this->getJson('/api/dashboard/'.$name)->json());
        }

        $this->app['auth']->forgetGuards();
        $this->withoutHeader('X-Session-Context');
        $this->signIn('unverified@example.test', false);
        $this->getJson('/api/dashboard/summary')->assertForbidden();
    }
}
