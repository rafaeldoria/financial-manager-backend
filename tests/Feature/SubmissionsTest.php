<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Concerns\CreatesFinancialData;
use Tests\Concerns\UsesBrowserSession;
use Tests\TestCase;

final class SubmissionsTest extends TestCase
{
    use CreatesFinancialData, RefreshDatabase, UsesBrowserSession;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now('America/Sao_Paulo')->setDate(2026, 12, 8)->setTime(13, 0));
    }

    public function test_every_creation_requires_a_uuid_submission_id(): void
    {
        $this->signIn('owner@example.test');
        $account = $this->account('50.00');
        $other = $this->account('0.00');
        $income = $this->incomeFields($account, $this->category('income'));
        $transfer = $this->transferFields($account, $other);
        $series = $this->seriesFields($account, $this->category('expense', 'Rent'));

        foreach ([['income', $income], ['transfers', $transfer], ['recurrences', $series]] as [$path, $fields]) {
            $this->postJson("/api/$path", [...$fields, 'submission_id' => null])->assertUnprocessable()->assertJsonValidationErrors('submission_id');
            $this->postJson("/api/$path", [...$fields, 'submission_id' => 'not-a-uuid'])->assertUnprocessable()->assertJsonValidationErrors('submission_id');
        }
        $this->assertDatabaseCount('entries', 0);
        $this->assertDatabaseCount('transfers', 0);
        $this->assertDatabaseCount('recurring_series', 0);
    }

    public function test_a_replayed_income_returns_the_existing_entry_and_never_credits_twice(): void
    {
        $this->signIn('owner@example.test');
        $account = $this->account('10.00');
        $fields = [...$this->incomeFields($account, $this->category('income')), 'status' => 'received', 'actual_date' => '2026-12-08'];

        $id = $this->postJson('/api/income', $fields)->assertCreated()->json('data.id');
        $this->postJson('/api/income', [...$fields, 'account_id' => (string) $account])->assertOk()->assertJsonPath('data.id', $id);
        $this->postJson('/api/income', [...$fields, 'amount' => '99.00'])->assertUnprocessable()->assertJsonValidationErrors('submission_id');

        $this->assertDatabaseCount('entries', 1);
        $this->assertBalance($account, '35.50');
        $this->deleteJson("/api/income/$id", ['confirmed' => true])->assertNoContent();
        $this->postJson('/api/income', $fields)->assertUnprocessable()->assertJsonValidationErrors('submission_id');
        $this->assertDatabaseCount('entries', 0);
    }

    public function test_an_expense_and_an_income_cannot_share_a_submission_id(): void
    {
        $this->signIn('owner@example.test');
        $account = $this->account('10.00');
        $income = $this->incomeFields($account, $this->category('income'));
        $this->postJson('/api/income', $income)->assertCreated();

        $this->postJson('/api/expenses', [...$income, 'category_id' => $this->category('expense', 'Food')])
            ->assertUnprocessable()->assertJsonValidationErrors('submission_id');
    }

    public function test_a_replayed_transfer_moves_the_money_once(): void
    {
        $this->signIn('owner@example.test');
        $source = $this->account('50.00');
        $destination = $this->account('0.00');
        $fields = $this->transferFields($source, $destination);

        $id = $this->postJson('/api/transfers', $fields)->assertCreated()->json('data.id');
        $this->postJson('/api/transfers', [...$fields, 'source_account_id' => (string) $source])->assertOk()->assertJsonPath('data.id', $id);
        $this->postJson('/api/transfers', [...$fields, 'amount' => '1.00'])->assertUnprocessable()->assertJsonValidationErrors('submission_id');

        $this->assertDatabaseCount('transfers', 1);
        $this->assertBalance($source, '30.00');
        $this->assertBalance($destination, '20.00');

        $this->deleteJson("/api/transfers/$id", ['confirmed' => true])->assertNoContent();
        $this->postJson('/api/transfers', $fields)->assertUnprocessable()->assertJsonValidationErrors('submission_id');
        $this->assertDatabaseCount('transfers', 0);
    }

    public function test_a_refused_transfer_does_not_consume_its_submission_id(): void
    {
        $this->signIn('owner@example.test');
        $source = $this->account('5.00');
        $destination = $this->account('0.00');
        $fields = $this->transferFields($source, $destination);

        $this->postJson('/api/transfers', $fields)->assertUnprocessable()->assertJsonPath('code', 'negative_balance');
        $this->assertDatabaseCount('submissions', 0);
        $this->postJson('/api/transfers', [...$fields, 'confirmed_balances' => [(string) $source => '-15.00']])->assertCreated();
        $this->assertBalance($source, '-15.00');
    }

    public function test_a_replayed_series_creates_one_series(): void
    {
        $this->signIn('owner@example.test');
        $fields = $this->seriesFields($this->account('0.00'), $this->category('expense', 'Rent'));

        $id = $this->postJson('/api/recurrences', $fields)->assertCreated()->json('data.id');
        $this->postJson('/api/recurrences', $fields)->assertOk()->assertJsonPath('data.id', $id);
        $this->postJson('/api/recurrences', [...$fields, 'account_id' => (string) $fields['account_id']])->assertOk()->assertJsonPath('data.id', $id);
        $this->postJson('/api/recurrences', [...$fields, 'frequency' => 'weekly'])->assertUnprocessable()->assertJsonValidationErrors('submission_id');

        $this->assertDatabaseCount('recurring_series', 1);
    }

    public function test_submission_ids_are_private_to_each_user(): void
    {
        $key = (string) Str::uuid();
        $this->signIn('first@example.test');
        $fields = [...$this->transferFields($this->account('50.00'), $this->account('0.00')), 'submission_id' => $key];
        $first = $this->postJson('/api/transfers', $fields)->assertCreated()->json('data.id');

        $this->signIn('second@example.test');
        $own = [...$this->transferFields($this->account('50.00'), $this->account('0.00')), 'submission_id' => $key];
        $second = $this->postJson('/api/transfers', $own)->assertCreated()->json('data.id');

        $this->assertNotSame($first, $second);
        $this->assertDatabaseCount('submissions', 2);
    }

    private function incomeFields(int $account, int $category): array
    {
        return ['description' => 'Salary', 'amount' => '25.50', 'expected_date' => '2026-12-08', 'account_id' => $account, 'category_id' => $category, 'submission_id' => (string) Str::uuid()];
    }

    private function transferFields(int $source, int $destination): array
    {
        return ['source_account_id' => $source, 'destination_account_id' => $destination, 'amount' => '20.00', 'operation_date' => '2026-12-08', 'submission_id' => (string) Str::uuid()];
    }

    private function seriesFields(int $account, int $category): array
    {
        return ['type' => 'expense', 'description' => 'Rent', 'amount' => '10.00', 'account_id' => $account, 'category_id' => $category, 'frequency' => 'monthly', 'start_date' => '2026-12-08', 'submission_id' => (string) Str::uuid()];
    }
}
