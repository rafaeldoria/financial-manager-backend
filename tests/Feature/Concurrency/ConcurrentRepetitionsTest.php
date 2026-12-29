<?php

namespace Tests\Feature\Concurrency;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Concerns\CreatesFinancialData;
use Tests\Concerns\RunsConcurrentRequests;
use Tests\Concerns\UsesBrowserSession;
use Tests\TestCase;

/** These tests commit real rows and send requests from separate processes against PostgreSQL. */
final class ConcurrentRepetitionsTest extends TestCase
{
    use CreatesFinancialData, RefreshDatabase, RunsConcurrentRequests, UsesBrowserSession {
        RunsConcurrentRequests::beginDatabaseTransaction insteadof RefreshDatabase;
    }

    private const LOCK_SOURCE = 'SELECT id FROM entries WHERE id = ? FOR UPDATE';

    private int $source;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now('America/Sao_Paulo')->setDate(2026, 12, 29)->setTime(13, 0));
        $this->signIn('owner@example.test');
        $this->source = $this->postJson('/api/expenses', [
            'submission_id' => (string) Str::uuid(), 'description' => 'Purchase', 'amount' => '10.00', 'expected_date' => '2027-01-08',
            'account_id' => $this->account('0.00'), 'category_id' => $this->category('expense'),
            'is_credit_card' => true, 'purchase_date' => '2026-12-20',
        ])->assertCreated()->json('data.id');
    }

    public function test_the_same_repetition_sent_twice_at_once_creates_one_set(): void
    {
        $request = $this->confirmation((string) Str::uuid());

        $results = $this->concurrently([$request, $request], self::LOCK_SOURCE, [$this->source]);

        $this->assertSame([201, 201], $this->statuses($results));
        $this->assertDatabaseCount('entries', 4);
    }

    public function test_two_pages_confirming_the_same_preview_at_once_create_one_set(): void
    {
        $results = $this->concurrently([
            $this->confirmation((string) Str::uuid()), $this->confirmation((string) Str::uuid()),
        ], self::LOCK_SOURCE, [$this->source]);

        $this->assertSame([201, 422], $this->statuses($results));
        $this->assertArrayHasKey('token', collect($results)->firstWhere('status', 422)['json']['errors']);
        $this->assertDatabaseCount('entries', 4);
    }

    public function test_a_change_to_the_original_that_is_still_committing_refuses_the_confirmation(): void
    {
        // The gate holds an uncommitted edit: the confirmation has to wait for it instead of copying the old amount.
        $results = $this->concurrently([$this->confirmation((string) Str::uuid())], 'UPDATE entries SET amount = 99 WHERE id = ?', [$this->source]);

        $this->assertSame([422], $this->statuses($results));
        $this->assertArrayHasKey('token', $results[0]['json']['errors']);
        $this->assertDatabaseCount('entries', 1);
    }

    private function confirmation(string $key): \Closure
    {
        $token = $this->getJson("/api/expenses/{$this->source}/repetitions?count=3")->json('data.token');

        return fn () => $this->postJson("/api/expenses/{$this->source}/repetitions", ['count' => 3, 'token' => $token, 'submission_id' => $key]);
    }
}
