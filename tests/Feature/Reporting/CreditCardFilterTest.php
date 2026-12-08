<?php

namespace Tests\Feature\Reporting;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Concerns\CreatesFinancialData;
use Tests\Concerns\UsesBrowserSession;
use Tests\TestCase;

final class CreditCardFilterTest extends TestCase
{
    use CreatesFinancialData, RefreshDatabase, UsesBrowserSession;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now('America/Sao_Paulo')->setDate(2026, 6, 15)->setTime(13, 0));
    }

    public function test_card_filter_lists_only_card_expenses_and_keeps_balances_unchanged(): void
    {
        $this->signIn('first@example.test');
        $wallet = $this->account('100.00');
        $other = $this->account('0.00');
        $expense = $this->category('expense');
        $income = $this->category('income');
        $this->card($wallet, $expense, '10.00', '2026-06-20');
        $this->card($wallet, $expense, '5.00', '2026-06-21', 'Lunch card');
        $this->entry('expenses', $wallet, $expense, '3.00', '2026-06-22');
        $this->entry('income', $wallet, $income, '7.00', '2026-06-23');
        $this->transfer($wallet, $other, '1.00', '2026-06-10');

        $all = $this->getJson('/api/cash-flow/movements?month=2026-06')->assertOk();
        $this->assertCount(5, $all->json('data.items'));
        $this->assertSame([true, true], array_values(array_column(array_filter($all->json('data.items'), fn ($i) => $i['kind'] === 'expense' && $i['is_credit_card']), 'is_credit_card')));
        $summary = $this->getJson('/api/cash-flow/summary?month=2026-06')->assertOk()->json('data');

        $filtered = $this->getJson('/api/cash-flow/movements?month=2026-06&credit_card=1')->assertOk()
            ->assertJsonCount(2, 'data.items')->assertJsonPath('data.subtotals', ['income' => '0.00', 'expense' => '15.00']);
        $this->assertSame([true, true], array_column($filtered->json('data.items'), 'is_credit_card'));
        $this->assertSame($summary, $this->getJson('/api/cash-flow/summary?month=2026-06&credit_card=1')->assertOk()->json('data'));

        $this->getJson('/api/cash-flow/movements?month=2026-06&credit_card=1&search=lunch')->assertOk()->assertJsonCount(1, 'data.items');
        $this->getJson('/api/cash-flow/movements?month=2026-06&credit_card=1&type=income')->assertOk()->assertJsonCount(0, 'data.items');
        $this->getJson('/api/cash-flow/movements?month=2026-06&credit_card=1&type=transfer')->assertOk()->assertJsonCount(0, 'data.items');
        $this->getJson('/api/cash-flow/movements?month=2026-06&credit_card=1&account_id='.$other)->assertOk()->assertJsonCount(0, 'data.items');
        $this->getJson('/api/cash-flow/movements?month=2026-06&credit_card=0')->assertOk()->assertJsonCount(5, 'data.items');
        $this->getJson('/api/cash-flow/movements?month=2026-06&credit_card=maybe')->assertUnprocessable();
    }

    public function test_other_users_card_purchases_never_appear(): void
    {
        $this->signIn('first@example.test');
        $this->card($this->account('10.00'), $this->category(), '4.00', '2026-06-20');

        $this->signIn('second@example.test');
        $this->getJson('/api/cash-flow/movements?month=2026-06&credit_card=1')->assertOk()->assertJsonCount(0, 'data.items');
    }

    private function card(int $account, int $category, string $amount, string $expected, string $description = 'Card'): int
    {
        return $this->postJson('/api/expenses', [
            'submission_id' => (string) Str::uuid(), 'description' => $description, 'amount' => $amount, 'expected_date' => $expected,
            'account_id' => $account, 'category_id' => $category, 'is_credit_card' => true, 'purchase_date' => '2026-06-01',
        ])->assertCreated()->json('data.id');
    }
}
