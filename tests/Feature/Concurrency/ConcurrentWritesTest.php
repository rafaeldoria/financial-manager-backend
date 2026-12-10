<?php

namespace Tests\Feature\Concurrency;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Concerns\CreatesFinancialData;
use Tests\Concerns\RunsConcurrentRequests;
use Tests\Concerns\UsesBrowserSession;
use Tests\TestCase;

/** These tests commit real rows and send requests from separate processes against PostgreSQL. */
final class ConcurrentWritesTest extends TestCase
{
    use CreatesFinancialData, RefreshDatabase, RunsConcurrentRequests, UsesBrowserSession {
        RunsConcurrentRequests::beginDatabaseTransaction insteadof RefreshDatabase;
    }

    private const LOCK_ACCOUNT = 'SELECT id FROM accounts WHERE id = ? FOR UPDATE';

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now('America/Sao_Paulo')->setDate(2026, 12, 8)->setTime(13, 0));
        $this->signIn('owner@example.test');
    }

    public function test_two_simultaneous_payments_cannot_overdraw_an_account(): void
    {
        $account = $this->account('100.00');
        $category = $this->category('expense');
        $payment = fn () => $this->postJson('/api/expenses', [
            'submission_id' => (string) Str::uuid(), 'description' => 'Rent', 'amount' => '80.00', 'expected_date' => '2026-12-08',
            'account_id' => $account, 'category_id' => $category, 'status' => 'paid', 'actual_date' => '2026-12-08',
        ]);

        $results = $this->concurrently([$payment, $payment], self::LOCK_ACCOUNT, [$account]);

        $this->assertSame([201, 422], $this->statuses($results));
        $refused = collect($results)->firstWhere('status', 422)['json'];
        $this->assertSame('negative_balance', $refused['code']);
        $this->assertSame('-60.00', $refused['resulting_balance']);
        $this->assertDatabaseCount('entries', 1);
        $this->assertBalance($account, '20.00');
    }

    public function test_the_same_expense_submission_sent_twice_at_once_creates_one_entry(): void
    {
        $account = $this->account('100.00');
        $fields = [
            'submission_id' => (string) Str::uuid(), 'description' => 'Lunch', 'amount' => '12.00', 'expected_date' => '2026-12-08',
            'account_id' => $account, 'category_id' => $this->category('expense'),
        ];
        $submit = fn () => $this->postJson('/api/expenses', $fields);

        $results = $this->concurrently([$submit, $submit], self::LOCK_ACCOUNT, [$account]);

        $this->assertSame([200, 201], $this->statuses($results));
        $this->assertSame($results[0]['json']['data']['id'], $results[1]['json']['data']['id']);
        $this->assertDatabaseCount('entries', 1);
        $this->assertDatabaseCount('submissions', 1);
    }

    public function test_two_simultaneous_transfers_cannot_overdraw_the_source_account(): void
    {
        $source = $this->account('3.00');
        $destination = $this->account('0.00');
        $transfer = fn () => $this->postJson('/api/transfers', [
            'source_account_id' => $source, 'destination_account_id' => $destination, 'amount' => '2.00', 'operation_date' => '2026-12-08',
        ]);

        $results = $this->concurrently([$transfer, $transfer], self::LOCK_ACCOUNT, [$source]);

        $this->assertSame([201, 422], $this->statuses($results));
        $this->assertDatabaseCount('transfers', 1);
        $this->assertBalance($source, '1.00');
        $this->assertBalance($destination, '2.00');
    }

    public function test_an_account_cannot_be_archived_while_a_pending_entry_is_being_added(): void
    {
        $account = $this->account('0.00');
        $this->entry('income', $account, $category = $this->category('income'), '10.00', '2026-12-01', '2026-12-01');
        $this->entry('expenses', $account, $this->category('expense'), '10.00', '2026-12-02', '2026-12-02');
        $archive = fn () => $this->postJson('/api/accounts/'.$account.'/archive');
        $addPending = fn () => $this->postJson('/api/income', [
            'description' => 'Refund', 'amount' => '5.00', 'expected_date' => '2026-12-20', 'account_id' => $account, 'category_id' => $category,
        ]);

        $results = $this->concurrently([$archive, $addPending], self::LOCK_ACCOUNT, [$account]);

        // Whichever runs first wins and the other is refused: an archived account never holds a pending entry.
        $this->assertContains($this->statuses($results), [[200, 422], [201, 422]]);
        $archived = (bool) DB::table('accounts')->where('id', $account)->value('archived');
        $pending = DB::table('entries')->where('account_id', $account)->whereNull('actual_date')->exists();
        $this->assertNotSame($archived, $pending);
    }

    public function test_two_simultaneous_preparations_generate_each_occurrence_once(): void
    {
        $account = $this->account('0.00');
        $series = $this->postJson('/api/recurrences', [
            'account_id' => $account, 'category_id' => $this->category('expense'), 'type' => 'expense', 'frequency' => 'monthly',
            'start_date' => '2026-07-31', 'amount' => '1.00', 'description' => 'Plan',
        ])->assertCreated()->json('data.id');
        $prepare = fn () => $this->postJson('/api/cash-flow/prepare', ['month' => '2026-12']);

        $results = $this->concurrently([$prepare, $prepare], 'SELECT id FROM recurring_series WHERE id = ? FOR UPDATE', [$series]);

        $this->assertSame([200, 200], $this->statuses($results));
        $this->assertDatabaseCount('entries', 6);
        $this->assertDatabaseCount('recurring_occurrences', 6);
    }

    public function test_simultaneous_bulk_payments_pay_each_expense_once(): void
    {
        $account = $this->account('100.00');
        $category = $this->category('expense');
        $ids = [];
        foreach (['10.00', '5.00'] as $amount) {
            $ids[] = $this->postJson('/api/expenses', [
                'submission_id' => (string) Str::uuid(), 'description' => 'Card', 'amount' => $amount, 'expected_date' => '2026-12-10',
                'account_id' => $account, 'category_id' => $category, 'is_credit_card' => true, 'purchase_date' => '2026-12-01',
            ])->assertCreated()->json('data.id');
        }
        $payment = fn (string $submission) => fn () => $this->postJson('/api/cash-flow/bulk-payment', [
            'submission_id' => $submission, 'account_id' => $account, 'month' => '2026-12', 'expected_date' => '2026-12-10',
            'actual_date' => '2026-12-08', 'expense_ids' => $ids, 'count' => 2, 'total' => '15.00',
        ]);
        $same = (string) Str::uuid();

        $retried = $this->concurrently([$payment($same), $payment($same)], self::LOCK_ACCOUNT, [$account]);
        $this->assertSame([200, 200], $this->statuses($retried));
        $this->assertBalance($account, '85.00');

        $other = $this->account('100.00');
        $second = $this->postJson('/api/expenses', [
            'submission_id' => (string) Str::uuid(), 'description' => 'Card', 'amount' => '1.00', 'expected_date' => '2026-12-10',
            'account_id' => $other, 'category_id' => $category, 'is_credit_card' => true, 'purchase_date' => '2026-12-01',
        ])->assertCreated()->json('data.id');
        $race = fn (string $submission) => fn () => $this->postJson('/api/cash-flow/bulk-payment', [
            'submission_id' => $submission, 'account_id' => $other, 'month' => '2026-12', 'expected_date' => '2026-12-10',
            'actual_date' => '2026-12-08', 'expense_ids' => [$second], 'count' => 1, 'total' => '1.00',
        ]);

        $results = $this->concurrently([$race((string) Str::uuid()), $race((string) Str::uuid())], self::LOCK_ACCOUNT, [$other]);
        $this->assertSame([200, 422], $this->statuses($results));
        $this->assertBalance($other, '99.00');
    }
}
