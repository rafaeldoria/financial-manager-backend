<?php

namespace Tests\Feature\Reporting;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Concerns\CreatesFinancialData;
use Tests\Concerns\UsesBrowserSession;
use Tests\TestCase;

/** CASHFLOW-006: the purchase date filter of the monthly list and bulk payment, and the page size. */
final class CashFlowPurchaseFilterTest extends TestCase
{
    use CreatesFinancialData, RefreshDatabase, UsesBrowserSession;

    private const LIST = '/api/cash-flow/movements?month=2026-12';

    private const PREVIEW = '/api/cash-flow/bulk-payment?month=2026-12';

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now('America/Sao_Paulo')->setDate(2026, 12, 15)->setTime(13, 0));
        $this->signIn('first@example.test');
    }

    public function test_the_filter_narrows_the_month_with_inclusive_bounds_and_subtotals_follow_the_list(): void
    {
        $wallet = $this->account('1000.00');
        $category = $this->category();
        $before = $this->expense($wallet, $category, '1.00', '2026-11-09');
        $start = $this->expense($wallet, $category, '2.00', '2026-11-10');
        $end = $this->expense($wallet, $category, '4.00', '2026-11-20', ['status' => 'paid', 'actual_date' => '2026-12-14']);
        $after = $this->expense($wallet, $category, '8.00', '2026-11-21');
        $without = $this->expense($wallet, $category, '16.00', null);
        // Purchased inside the range but dated outside the month, so the filter must not bring it in.
        $this->expense($wallet, $category, '32.00', '2026-11-15', ['expected_date' => '2027-01-10']);
        $this->entry('income', $wallet, $this->category('income'), '64.00', '2026-12-11');
        $this->transfer($wallet, $this->account(), '5.00', '2026-12-11');

        $this->assertListed([$before, $start, $end, $after, $without], '', expense: '31.00', income: '64.00', others: 2);
        $this->assertListed([$start, $end], '&purchase_from=2026-11-10&purchase_to=2026-11-20', expense: '6.00');
        $this->assertListed([$start, $end, $after], '&purchase_from=2026-11-10', expense: '14.00');
        $this->assertListed([$before, $start, $end], '&purchase_to=2026-11-20', expense: '7.00');
        $this->assertListed([$start], '&purchase_from=2026-11-10&purchase_to=2026-11-10', expense: '2.00');
        $this->assertListed([], '&purchase_from=2026-10-01&purchase_to=2026-10-31', expense: '0.00');
        // An empty bound is no bound.
        $this->assertListed([$before, $start, $end, $after, $without], '&purchase_from=&purchase_to=', expense: '31.00', income: '64.00', others: 2);

        $this->getJson(self::LIST.'&purchase_from=2026-11-10')->assertJsonPath('data.items.0.purchase_date', '2026-11-10');
    }

    public function test_the_filter_combines_with_every_existing_filter(): void
    {
        $wallet = $this->account('1000.00');
        $bank = $this->account('1000.00');
        $category = $this->category();
        $other = $this->category('expense', 'Other');
        $match = $this->card($wallet, $category, '1.00', '2026-11-10', ['description' => 'Café']);
        $this->card($bank, $category, '2.00', '2026-11-10', ['description' => 'Café']);
        $this->card($wallet, $other, '4.00', '2026-11-10', ['description' => 'Café']);
        $this->card($wallet, $category, '8.00', '2026-11-10', ['description' => 'Market']);
        $pix = $this->expense($wallet, $category, '16.00', '2026-11-10', ['description' => 'Café', 'payment_method' => 'pix']);
        $this->card($wallet, $category, '32.00', '2026-10-01', ['description' => 'Café']);
        $this->entry('income', $wallet, $this->category('income'), '64.00', '2026-12-11');
        $this->transfer($wallet, $bank, '5.00', '2026-12-11');

        $filters = '&purchase_from=2026-11-01&purchase_to=2026-11-30&account_id='.$wallet.'&category_id='.$category.'&search=cafe';
        $this->assertListed([$match, $pix], $filters, expense: '17.00');
        $this->assertListed([$match, $pix], $filters.'&type=expense', expense: '17.00');
        $this->assertListed([$match], $filters.'&credit_card=1', expense: '1.00');
        $this->assertListed([], $filters.'&type=income', expense: '0.00');
        $this->assertListed([], $filters.'&type=transfer', expense: '0.00');
        // Alone, each of these types would list a movement.
        $this->assertCount(1, $this->getJson(self::LIST.'&type=transfer')->json('data.items'));
        $this->getJson(self::LIST.'&type=transfer&purchase_to=2026-12-31')->assertJsonCount(0, 'data.items');
        $this->assertCount(1, $this->getJson(self::LIST.'&account_id='.$bank.'&type=transfer')->json('data.items'));
        $this->getJson(self::LIST.'&account_id='.$bank.'&purchase_from=2026-01-01')->assertJsonCount(1, 'data.items');
    }

    public function test_the_summary_is_the_same_with_and_without_the_filter(): void
    {
        $wallet = $this->account('100.00');
        $category = $this->category();
        $this->card($wallet, $category, '10.00', '2026-11-10');
        $this->expense($wallet, $category, '3.00', null);
        $this->entry('income', $wallet, $this->category('income'), '7.00', '2026-12-11', '2026-12-11');

        foreach (['', '&account_id='.$wallet] as $scope) {
            $summary = $this->getJson('/api/cash-flow/summary?month=2026-12'.$scope)->assertOk()->json('data');
            $this->assertSame($summary, $this->getJson('/api/cash-flow/summary?month=2026-12'.$scope.'&purchase_from=2026-11-01&purchase_to=2026-11-30')->assertOk()->json('data'));
            // The summary does not take the range, so even a refused one leaves it unchanged.
            $this->assertSame($summary, $this->getJson('/api/cash-flow/summary?month=2026-12'.$scope.'&purchase_from=2026-11-30&purchase_to=2026-11-01')->assertOk()->json('data'));
        }
    }

    public function test_an_invalid_range_is_rejected_by_the_list_and_both_bulk_requests(): void
    {
        $wallet = $this->account('100.00');
        $id = $this->card($wallet, $this->category(), '10.00', '2026-11-10');

        $invalid = [
            'purchase_to' => ['purchase_from' => '2026-11-11', 'purchase_to' => '2026-11-10'],
            'purchase_from' => ['purchase_from' => '10/11/2026'],
        ];
        foreach ($invalid as $field => $range) {
            $query = '&'.http_build_query($range);
            $this->getJson(self::LIST.$query)->assertUnprocessable()->assertJsonValidationErrors($field);
            $this->getJson(self::PREVIEW.'&account_id='.$wallet.$query)->assertUnprocessable()->assertJsonValidationErrors($field);
            $this->postJson('/api/cash-flow/bulk-payment', [...$this->payment($wallet, [$id], '10.00'), ...$range])->assertUnprocessable()->assertJsonValidationErrors($field);
        }
        $this->getJson(self::LIST.'&purchase_from=2026-11-11&purchase_to=2026-11-10')->assertJsonPath('errors.purchase_to.0', 'The purchase date to field must be a date after or equal to purchase date from.');

        $this->assertDatabaseHas('entries', ['id' => $id, 'actual_date' => null]);
    }

    public function test_the_list_returns_20_items_by_default_and_the_chosen_page_size(): void
    {
        $wallet = $this->account('1000.00');
        $category = $this->category();
        for ($i = 0; $i < 27; $i++) {
            $this->expense($wallet, $category, '1.00', '2026-11-10');
        }

        $this->getJson(self::LIST)->assertOk()->assertJsonCount(20, 'data.items')->assertJsonPath('data.has_more', true);
        $this->getJson(self::LIST.'&per_page=10&page=3')->assertOk()->assertJsonCount(7, 'data.items')
            ->assertJsonPath('data.has_more', false)->assertJsonPath('data.subtotals.expense', '27.00');
        $this->getJson(self::LIST.'&per_page=25')->assertOk()->assertJsonCount(25, 'data.items')->assertJsonPath('data.has_more', true);
        $this->getJson(self::LIST.'&per_page=50')->assertOk()->assertJsonCount(27, 'data.items')->assertJsonPath('data.has_more', false);
        $this->getJson(self::LIST.'&per_page=100')->assertOk()->assertJsonCount(27, 'data.items');
        $this->getJson(self::LIST.'&per_page=25&page=2&purchase_from=2026-11-10')->assertOk()->assertJsonCount(2, 'data.items');

        foreach (['0', '20', '101', '-10', 'all', ''] as $size) {
            $this->getJson(self::LIST.'&per_page='.$size)->assertUnprocessable()->assertJsonValidationErrors('per_page');
        }
    }

    public function test_bulk_payment_settles_exactly_the_filtered_set_and_a_retry_returns_the_same_result(): void
    {
        $wallet = $this->account('100.00');
        $category = $this->category();
        $outside = $this->card($wallet, $category, '1.00', '2026-11-09');
        $first = $this->card($wallet, $category, '2.00', '2026-11-10');
        $last = $this->card($wallet, $category, '4.00', '2026-11-20');
        $later = $this->card($wallet, $category, '8.00', '2026-11-21');
        $range = ['purchase_from' => '2026-11-10', 'purchase_to' => '2026-11-20'];
        $query = '&account_id='.$wallet.'&'.http_build_query($range);

        $listed = array_column($this->getJson(self::LIST.$query.'&credit_card=1')->assertOk()->json('data.items'), 'id');
        $this->getJson(self::PREVIEW.$query)->assertOk()->assertJsonCount(1, 'data.groups')
            ->assertJsonPath('data.groups.0.count', 2)->assertJsonPath('data.groups.0.total', '6.00')
            ->assertJsonPath('data.groups.0.expense_ids', [$first, $last]);
        $this->assertSame([$first, $last], $listed);

        // The same set cannot be confirmed without the filter that shaped it, nor the whole month with it.
        $request = [...$this->payment($wallet, [$first, $last], '6.00'), ...$range];
        $this->postJson('/api/cash-flow/bulk-payment', array_diff_key($request, $range))->assertUnprocessable()->assertJsonValidationErrors('expense_ids');
        $this->postJson('/api/cash-flow/bulk-payment', [...$this->payment($wallet, [$outside, $first, $last, $later], '15.00'), ...$range])->assertUnprocessable()->assertJsonValidationErrors('expense_ids');
        $this->assertBalance($wallet, '100.00');

        $this->postJson('/api/cash-flow/bulk-payment', $request)->assertOk()->assertJsonPath('data.count', 2)->assertJsonPath('data.total', '6.00');
        $this->postJson('/api/cash-flow/bulk-payment', $request)->assertOk()->assertJsonPath('data.total', '6.00');
        $this->assertBalance($wallet, '94.00');
        foreach ([$first => '2026-12-14', $last => '2026-12-14', $outside => null, $later => null] as $id => $paid) {
            $this->assertDatabaseHas('entries', ['id' => $id, 'actual_date' => $paid]);
        }
    }

    public function test_a_filtered_set_that_changed_is_rejected_without_side_effects(): void
    {
        $wallet = $this->account('100.00');
        $category = $this->category();
        $ids = [$this->card($wallet, $category, '2.00', '2026-11-10'), $this->card($wallet, $category, '4.00', '2026-11-20')];
        $range = ['purchase_from' => '2026-11-10', 'purchase_to' => '2026-11-20'];
        $request = [...$this->payment($wallet, $ids, '6.00'), ...$range];

        $added = $this->card($wallet, $category, '1.00', '2026-11-15');
        $this->postJson('/api/cash-flow/bulk-payment', $request)->assertUnprocessable()->assertJsonValidationErrors('expense_ids');
        $this->deleteJson('/api/expenses/'.$added, ['confirmed' => true])->assertNoContent();

        // Moving a purchase date out of the range changes the set too.
        $this->patchJson('/api/expenses/'.$ids[1], ['status' => 'pending', 'description' => 'Card', 'amount' => '4.00', 'expected_date' => '2026-12-20',
            'account_id' => $wallet, 'category_id' => $category, 'is_credit_card' => true, 'purchase_date' => '2026-11-21'])->assertOk();
        $this->postJson('/api/cash-flow/bulk-payment', [...$request, 'submission_id' => (string) Str::uuid()])->assertUnprocessable()->assertJsonValidationErrors('expense_ids');

        $this->assertBalance($wallet, '100.00');
        $this->assertDatabaseMissing('entries', ['actual_date' => '2026-12-14']);
    }

    public function test_bulk_payment_applies_the_search_the_list_applies_even_when_it_is_a_zero(): void
    {
        $wallet = $this->account('100.00');
        $category = $this->category();
        $match = $this->card($wallet, $category, '2.00', '2026-11-10', ['description' => 'Flight 0']);
        $this->card($wallet, $category, '4.00', '2026-11-10', ['description' => 'Market']);

        $this->getJson(self::PREVIEW.'&account_id='.$wallet.'&search=0')->assertOk()->assertJsonPath('data.groups.0.expense_ids', [$match]);
        $this->postJson('/api/cash-flow/bulk-payment', [...$this->payment($wallet, [$match], '2.00'), 'search' => '0'])->assertOk();

        $this->assertBalance($wallet, '98.00');
    }

    public function test_the_filter_never_reaches_another_users_entries(): void
    {
        $wallet = $this->account('100.00');
        $category = $this->category();
        $id = $this->card($wallet, $category, '10.00', '2026-11-10');
        $request = [...$this->payment($wallet, [$id], '10.00'), 'purchase_from' => '2026-11-01'];

        $this->signIn('second@example.test');
        $this->getJson(self::LIST.'&purchase_from=2026-11-01')->assertOk()->assertJsonCount(0, 'data.items')->assertJsonPath('data.subtotals.expense', '0.00');
        $this->getJson(self::LIST.'&purchase_from=2026-11-01&account_id='.$wallet)->assertUnprocessable();
        $this->getJson(self::PREVIEW.'&purchase_from=2026-11-01&account_id='.$wallet)->assertUnprocessable();
        $this->postJson('/api/cash-flow/bulk-payment', $request)->assertUnprocessable();
        // With their own account, another user's expense is not part of the set either.
        $this->postJson('/api/cash-flow/bulk-payment', [...$request, 'account_id' => $this->account('100.00')])->assertUnprocessable()->assertJsonValidationErrors('expense_ids');

        $this->assertDatabaseHas('entries', ['id' => $id, 'actual_date' => null]);
    }

    /**
     * The expenses listed under the filters, apart from `$others` income and transfer rows.
     *
     * @param  list<int>  $expenses
     */
    private function assertListed(array $expenses, string $filters, string $expense, string $income = '0.00', int $others = 0): void
    {
        $response = $this->getJson(self::LIST.$filters)->assertOk()->assertJsonPath('data.subtotals', ['income' => $income, 'expense' => $expense]);
        $items = $response->json('data.items');
        $ids = array_column(array_filter($items, fn (array $item): bool => $item['kind'] === 'expense'), 'id');

        $this->assertEqualsCanonicalizing($expenses, $ids);
        $this->assertCount(count($expenses) + $others, $items);
    }

    /** @param array<string, mixed> $extra */
    private function expense(int $account, int $category, string $amount, ?string $purchased, array $extra = []): int
    {
        return $this->postJson('/api/expenses', [
            'submission_id' => (string) Str::uuid(), 'description' => 'Expense', 'amount' => $amount, 'expected_date' => '2026-12-10',
            'account_id' => $account, 'category_id' => $category, ...($purchased === null ? [] : ['purchase_date' => $purchased]), ...$extra,
        ])->assertCreated()->json('data.id');
    }

    /** @param array<string, mixed> $extra */
    private function card(int $account, int $category, string $amount, string $purchased, array $extra = []): int
    {
        return $this->expense($account, $category, $amount, $purchased, ['description' => 'Card', 'expected_date' => '2026-12-20', 'is_credit_card' => true, ...$extra]);
    }

    /**
     * @param  list<int>  $ids
     * @return array<string, mixed>
     */
    private function payment(int $account, array $ids, string $total): array
    {
        return [
            'submission_id' => (string) Str::uuid(), 'account_id' => $account, 'month' => '2026-12', 'expected_date' => '2026-12-20',
            'actual_date' => '2026-12-14', 'expense_ids' => $ids, 'count' => count($ids), 'total' => $total,
        ];
    }
}
