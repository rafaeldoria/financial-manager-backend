<?php

namespace Tests\Feature\Entries;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Concerns\CreatesFinancialData;
use Tests\Concerns\UsesBrowserSession;
use Tests\TestCase;

final class BulkPaymentTest extends TestCase
{
    use CreatesFinancialData, RefreshDatabase, UsesBrowserSession;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now('America/Sao_Paulo')->setDate(2026, 12, 8)->setTime(13, 0));
        $this->signIn('first@example.test');
    }

    public function test_preview_groups_every_eligible_expense_by_expected_date_beyond_the_first_page(): void
    {
        $account = $this->account('100.00');
        $category = $this->category();
        for ($i = 0; $i < 22; $i++) {
            $this->card($account, $category, '1.00', '2026-12-10');
        }
        $this->card($account, $category, '2.50', '2026-12-20');
        $this->card($account, $category, '9.00', '2026-12-10', ['is_credit_card' => false]);
        $this->card($account, $category, '9.00', '2026-12-10', ['status' => 'paid', 'actual_date' => '2026-12-08']);
        $this->card($this->account(), $category, '9.00', '2026-12-10');

        $groups = $this->getJson('/api/cash-flow/bulk-payment?month=2026-12&account_id='.$account)->assertOk()->assertJsonPath('data.today', '2026-12-08')->json('data.groups');
        $this->assertSame(['2026-12-10', '2026-12-20'], array_column($groups, 'expected_date'));
        $this->assertSame([22, 1], array_column($groups, 'count'));
        $this->assertSame(['22.00', '2.50'], array_column($groups, 'total'));
        $this->getJson('/api/cash-flow/bulk-payment?month=2026-12')->assertUnprocessable();
    }

    public function test_preview_search_matches_descriptions_ignoring_case_and_accents(): void
    {
        $account = $this->account('100.00');
        $category = $this->category();
        $this->card($account, $category, '3.00', '2026-12-10', ['description' => 'Café da manhã']);
        $this->card($account, $category, '4.00', '2026-12-10', ['description' => 'Market']);
        $base = '/api/cash-flow/bulk-payment?month=2026-12&account_id='.$account.'&search=';

        foreach (['cafe', 'CAFE', 'Cafe', 'CAFÉ', 'MANHA'] as $search) {
            $this->getJson($base.urlencode($search))->assertOk()->assertJsonPath('data.groups.0.total', '3.00')->assertJsonPath('data.groups.0.count', 1);
        }
        $this->getJson($base.'tea')->assertOk()->assertJsonCount(0, 'data.groups');
    }

    public function test_confirmed_set_is_paid_once_without_creating_records_and_a_retry_returns_the_same_result(): void
    {
        $account = $this->account('100.00');
        $category = $this->category();
        $ids = [$this->card($account, $category, '10.00', '2026-12-10'), $this->card($account, $category, '5.25', '2026-12-10')];
        $other = $this->card($account, $category, '1.00', '2026-12-20');
        $request = $this->payload($account, $ids, '15.25');

        $this->postJson('/api/cash-flow/bulk-payment', $request)->assertOk()->assertJsonPath('data.count', 2)->assertJsonPath('data.items.0.status', 'paid');
        $this->assertBalance($account, '84.75');
        $this->postJson('/api/cash-flow/bulk-payment', $request)->assertOk()->assertJsonPath('data.total', '15.25');
        $this->assertBalance($account, '84.75');
        $this->assertDatabaseCount('entries', 3);
        $this->assertDatabaseHas('entries', ['id' => $ids[0], 'expected_date' => '2026-12-10', 'actual_date' => '2026-12-08']);
        $this->assertDatabaseHas('entries', ['id' => $other, 'actual_date' => null]);
        $this->assertDatabaseCount('transfers', 0);

        // A new submission cannot pay the same expenses again.
        $this->postJson('/api/cash-flow/bulk-payment', [...$request, 'submission_id' => (string) Str::uuid()])->assertUnprocessable()->assertJsonValidationErrors('expense_ids');
        $this->assertBalance($account, '84.75');
        $this->postJson('/api/cash-flow/bulk-payment', [...$request, 'total' => '15.00'])->assertUnprocessable()->assertJsonValidationErrors('submission_id');
    }

    public function test_a_changed_set_or_amount_is_rejected_without_side_effects(): void
    {
        $account = $this->account('100.00');
        $category = $this->category();
        $ids = [$this->card($account, $category, '10.00', '2026-12-10'), $this->card($account, $category, '5.00', '2026-12-10')];
        $request = $this->payload($account, $ids, '15.00');

        $late = $this->card($account, $category, '1.00', '2026-12-10');
        $this->postJson('/api/cash-flow/bulk-payment', $request)->assertUnprocessable()->assertJsonValidationErrors('expense_ids');
        $this->deleteJson('/api/expenses/'.$late, ['confirmed' => true])->assertNoContent();

        $this->patchJson('/api/expenses/'.$ids[1], $this->editFields($account, $category, '6.00'))->assertOk();
        $this->postJson('/api/cash-flow/bulk-payment', [...$request, 'submission_id' => (string) Str::uuid()])->assertUnprocessable();
        $this->patchJson('/api/expenses/'.$ids[1], $this->editFields($account, $category, '5.00'))->assertOk();

        $this->postJson('/api/cash-flow/bulk-payment', [...$this->payload($account, [$ids[0]], '10.00')])->assertUnprocessable();
        $this->postJson('/api/cash-flow/bulk-payment', [...$request, 'submission_id' => (string) Str::uuid(), 'actual_date' => '2026-12-09'])->assertUnprocessable()->assertJsonValidationErrors('actual_date');
        $this->assertBalance($account, '100.00');
        $this->assertDatabaseCount('entries', 2);
        $this->assertDatabaseMissing('entries', ['actual_date' => '2026-12-08']);
    }

    public function test_a_negative_result_needs_the_exact_balance_and_a_declined_confirmation_changes_nothing(): void
    {
        $account = $this->account('10.00');
        $category = $this->category();
        $ids = [$this->card($account, $category, '8.00', '2026-12-10'), $this->card($account, $category, '7.00', '2026-12-10')];
        $request = $this->payload($account, $ids, '15.00');

        $this->postJson('/api/cash-flow/bulk-payment', $request)->assertUnprocessable()
            ->assertJsonPath('code', 'negative_balance')->assertJsonPath('resulting_balance', '-5.00');
        $this->postJson('/api/cash-flow/bulk-payment', [...$request, 'confirmed_balances' => [$account => '-4.00']])->assertUnprocessable()->assertJsonPath('code', 'negative_balance');
        $this->assertBalance($account, '10.00');
        $this->assertDatabaseMissing('entries', ['actual_date' => '2026-12-08']);

        $this->postJson('/api/cash-flow/bulk-payment', [...$request, 'confirmed_balances' => [$account => '-5.00']])->assertOk();
        $this->assertBalance($account, '-5.00');
    }

    public function test_other_users_expenses_are_never_paid(): void
    {
        $account = $this->account('100.00');
        $category = $this->category();
        $id = $this->card($account, $category, '10.00', '2026-12-10');
        $request = $this->payload($account, [$id], '10.00');

        $this->signIn('second@example.test');
        $this->postJson('/api/cash-flow/bulk-payment', $request)->assertUnprocessable();
        $this->getJson('/api/cash-flow/bulk-payment?month=2026-12&account_id='.$account)->assertUnprocessable();

        $this->assertDatabaseHas('entries', ['id' => $id, 'actual_date' => null]);
    }

    /** @param array<string, mixed> $extra */
    private function card(int $account, int $category, string $amount, string $expected, array $extra = []): int
    {
        return $this->postJson('/api/expenses', [
            'submission_id' => (string) Str::uuid(), 'description' => 'Card', 'amount' => $amount, 'expected_date' => $expected,
            'account_id' => $account, 'category_id' => $category, 'is_credit_card' => true, 'purchase_date' => '2026-12-01', ...$extra,
        ])->assertCreated()->json('data.id');
    }

    private function payload(int $account, array $ids, string $total): array
    {
        return [
            'submission_id' => (string) Str::uuid(), 'account_id' => $account, 'month' => '2026-12', 'expected_date' => '2026-12-10',
            'actual_date' => '2026-12-08', 'expense_ids' => $ids, 'count' => count($ids), 'total' => $total,
        ];
    }

    private function editFields(int $account, int $category, string $amount): array
    {
        return ['status' => 'pending', 'description' => 'Card', 'amount' => $amount, 'expected_date' => '2026-12-10', 'account_id' => $account,
            'category_id' => $category, 'is_credit_card' => true, 'purchase_date' => '2026-12-01'];
    }
}
