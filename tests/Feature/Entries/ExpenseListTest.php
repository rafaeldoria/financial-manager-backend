<?php

namespace Tests\Feature\Entries;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Concerns\CreatesFinancialData;
use Tests\Concerns\UsesBrowserSession;
use Tests\TestCase;

final class ExpenseListTest extends TestCase
{
    use CreatesFinancialData, RefreshDatabase, UsesBrowserSession;

    private int $wallet;

    private int $card;

    private int $food;

    private int $home;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now('America/Sao_Paulo')->setDate(2026, 12, 8)->setTime(13, 0));
    }

    public function test_the_list_without_parameters_keeps_twenty_per_page_newest_first(): void
    {
        $this->seedOwner();
        $this->getJson('/api/expenses')->assertOk()->assertExactJson(['data' => ['items' => [], 'page' => 1, 'has_more' => false]]);

        $ids = $this->expenses(21);

        $first = $this->getJson('/api/expenses')->assertOk()->assertJsonPath('data.page', 1)->assertJsonPath('data.has_more', true);
        $this->assertSame(array_reverse(array_slice($ids, 1)), $first->json('data.items.*.id'));
        // The previous SPA asks for a page only.
        $this->getJson('/api/expenses?page=2')->assertOk()->assertJsonPath('data.items.*.id', [$ids[0]])->assertJsonPath('data.has_more', false);
        $this->getJson('/api/expenses?page=3')->assertOk()->assertJsonPath('data.items', [])->assertJsonPath('data.has_more', false);
    }

    public function test_each_page_size_is_honoured_and_other_values_are_refused(): void
    {
        $this->seedOwner();
        $ids = $this->expenses(26);

        foreach ([10, 25, 50, 100] as $size) {
            $response = $this->getJson("/api/expenses?per_page={$size}")->assertOk()->assertJsonPath('data.has_more', $size < 26);
            $this->assertCount(min($size, 26), $response->json('data.items'));
        }
        $this->getJson('/api/expenses?per_page=10&page=3')->assertOk()->assertJsonPath('data.has_more', false)
            ->assertJsonPath('data.items.*.id', array_reverse(array_slice($ids, 0, 6)));

        foreach (['0', '1', '20', '101', '-10', '10.5', 'all', ''] as $size) {
            $this->getJson("/api/expenses?per_page={$size}")->assertUnprocessable()->assertJsonValidationErrors('per_page');
        }
        $this->getJson('/api/expenses?per_page[]=10')->assertUnprocessable()->assertJsonValidationErrors('per_page');
    }

    public function test_account_category_and_status_filters_combine_with_and(): void
    {
        $this->seedOwner();
        $a = $this->expense($this->wallet, $this->food);
        $b = $this->expense($this->wallet, $this->home, actual: '2026-12-05');
        $c = $this->expense($this->card, $this->food, actual: '2026-12-06');
        $d = $this->expense($this->card, $this->home);

        $this->assertListed("account_id={$this->wallet}", [$b, $a]);
        $this->assertListed("category_id={$this->food}", [$c, $a]);
        $this->assertListed('status=pending', [$d, $a]);
        $this->assertListed('status=paid', [$c, $b]);
        $this->assertListed("account_id={$this->card}&category_id={$this->food}&status=paid", [$c]);
        $this->assertListed("account_id={$this->card}&category_id={$this->food}&status=pending", []);
        $this->assertListed('account_id=&category_id=&status=&search=&purchase_from=&purchase_to=&expected_from=&expected_to=', [$d, $c, $b, $a]);

        foreach (['status' => 'received', 'account_id' => '0', 'category_id' => 'food'] as $field => $value) {
            $this->getJson("/api/expenses?{$field}={$value}")->assertUnprocessable()->assertJsonValidationErrors($field);
        }
    }

    public function test_date_ranges_are_inclusive_open_ended_and_skip_missing_purchase_dates_only_when_used(): void
    {
        $this->seedOwner();
        $none = $this->expense($this->wallet, $this->food, expected: '2026-12-10');
        $first = $this->expense($this->wallet, $this->food, expected: '2026-12-09', purchase: '2026-11-01');
        $middle = $this->expense($this->wallet, $this->food, expected: '2026-12-10', purchase: '2026-11-15');
        $last = $this->expense($this->wallet, $this->food, expected: '2026-12-11', purchase: '2026-11-30');

        $this->assertListed('purchase_from=2026-11-15', [$last, $middle]);
        $this->assertListed('purchase_to=2026-11-15', [$middle, $first]);
        $this->assertListed('purchase_from=2026-11-01&purchase_to=2026-11-30', [$last, $middle, $first]);
        $this->assertListed('purchase_from=2026-11-15&purchase_to=2026-11-15', [$middle]);
        $this->assertListed('purchase_from=2026-11-02&purchase_to=2026-11-14', []);

        $this->assertListed('expected_from=2026-12-10', [$last, $middle, $none]);
        $this->assertListed('expected_to=2026-12-10', [$middle, $first, $none]);
        $this->assertListed('expected_from=2026-12-10&expected_to=2026-12-10', [$middle, $none]);
        $this->assertListed('expected_from=2026-12-10&purchase_to=2026-11-15', [$middle]);
        $this->getJson('/api/expenses')->assertOk()->assertJsonPath('data.items.3.purchase_date', null);

        foreach (['purchase', 'expected'] as $range) {
            $this->getJson("/api/expenses?{$range}_from=2026-12-02&{$range}_to=2026-12-01")
                ->assertUnprocessable()->assertJsonValidationErrors("{$range}_to");
            foreach (['2026-02-30', '01/12/2026', '0999-12-31', 'today'] as $date) {
                $this->getJson("/api/expenses?{$range}_from={$date}")->assertUnprocessable()->assertJsonValidationErrors("{$range}_from");
                $this->getJson("/api/expenses?{$range}_to={$date}")->assertUnprocessable()->assertJsonValidationErrors("{$range}_to");
            }
        }
    }

    public function test_search_ignores_case_and_accents_and_matches_wildcards_literally(): void
    {
        $this->seedOwner();
        $coffee = $this->expense($this->wallet, $this->food, description: 'Café da manhã');
        $percent = $this->expense($this->wallet, $this->food, description: '100% cotton');
        $underscore = $this->expense($this->wallet, $this->food, description: 'file_name');
        $plain = $this->expense($this->wallet, $this->food, description: '1000 filename');

        $this->assertListed('search='.urlencode('CAFE'), [$coffee]);
        $this->assertListed('search='.urlencode('manhã'), [$coffee]);
        $this->assertListed('search='.urlencode('%'), [$percent]);
        $this->assertListed('search='.urlencode('_'), [$underscore]);
        $this->assertListed('search='.urlencode('100%'), [$percent]);
        $this->assertListed('search='.urlencode('  '), [$plain, $underscore, $percent, $coffee]);
        $this->getJson('/api/expenses?search='.str_repeat('a', 101))->assertUnprocessable()->assertJsonValidationErrors('search');
    }

    public function test_filters_apply_across_pages(): void
    {
        $this->seedOwner();
        $matching = $this->expenses(11);
        $this->expense($this->card, $this->home);

        $this->getJson("/api/expenses?account_id={$this->wallet}&per_page=10")->assertOk()->assertJsonPath('data.has_more', true)
            ->assertJsonPath('data.items.*.id', array_reverse(array_slice($matching, 1)));
        $this->getJson("/api/expenses?account_id={$this->wallet}&per_page=10&page=2")->assertOk()->assertJsonPath('data.has_more', false)
            ->assertJsonPath('data.items.*.id', [$matching[0]]);
    }

    public function test_an_archived_account_can_be_filtered(): void
    {
        $this->seedOwner();
        $account = $this->account('0.01');
        $id = $this->expense($account, $this->food, actual: '2026-12-05');
        $this->postJson("/api/accounts/{$account}/archive")->assertOk();

        $this->assertListed("account_id={$account}", [$id]);
    }

    public function test_filters_never_reach_another_users_expenses_or_income(): void
    {
        $this->seedOwner();
        $mine = $this->expense($this->wallet, $this->food, description: 'Shared words', purchase: '2026-12-01');
        $income = $this->category('income');
        $this->postJson('/api/income', ['description' => 'Shared words', 'amount' => '1.00', 'expected_date' => '2026-12-08', 'account_id' => $this->wallet, 'category_id' => $income, 'submission_id' => (string) Str::uuid()])->assertCreated();
        $this->assertListed('search=Shared', [$mine]);
        $owner = [$this->wallet, $this->food];

        $this->signIn('second@example.test');
        [$account, $category] = [$this->account('100.00'), $this->category('expense')];
        $theirs = $this->expense($account, $category, description: 'Shared words', purchase: '2026-12-01');

        $this->assertListed('', [$theirs]);
        $this->assertListed("account_id={$owner[0]}", []);
        $this->assertListed("category_id={$owner[1]}", []);
        $this->assertListed("account_id={$owner[0]}&category_id={$owner[1]}&search=Shared", []);
        $this->assertListed('search=Shared&purchase_from=2026-12-01&status=pending&per_page=100', [$theirs]);
    }

    public function test_the_income_list_ignores_the_expense_parameters(): void
    {
        $this->seedOwner();
        $income = $this->category('income');
        $this->postJson('/api/income', ['description' => 'Salary', 'amount' => '1.00', 'expected_date' => '2026-12-08', 'account_id' => $this->wallet, 'category_id' => $income, 'submission_id' => (string) Str::uuid()])->assertCreated();

        $this->getJson('/api/income?per_page=1&search=nothing&status=paid&purchase_from=bad')->assertOk()
            ->assertJsonCount(1, 'data.items');
    }

    private function seedOwner(): void
    {
        $this->signIn('owner@example.test');
        $this->wallet = $this->account('1000.00');
        $this->card = $this->account('1000.00');
        $this->food = $this->category('expense', 'Food');
        $this->home = $this->category('expense', 'Home');
    }

    private function expense(int $account, int $category, string $expected = '2026-12-08', ?string $actual = null, ?string $purchase = null, string $description = 'Expense'): int
    {
        return $this->postJson('/api/expenses', [
            'description' => $description, 'amount' => '0.01', 'expected_date' => $expected, 'account_id' => $account,
            'category_id' => $category, 'submission_id' => (string) Str::uuid(),
            ...($actual === null ? [] : ['status' => 'paid', 'actual_date' => $actual]),
            ...($purchase === null ? [] : ['purchase_date' => $purchase]),
        ])->assertCreated()->json('data.id');
    }

    /** @return list<int> Ids in creation order. */
    private function expenses(int $count): array
    {
        return array_map(fn () => $this->expense($this->wallet, $this->food), range(1, $count));
    }

    /** @param list<int> $ids */
    private function assertListed(string $query, array $ids): void
    {
        $this->getJson('/api/expenses?'.$query)->assertOk()->assertJsonPath('data.items.*.id', $ids);
    }
}
