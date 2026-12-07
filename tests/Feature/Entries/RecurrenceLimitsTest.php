<?php

namespace Tests\Feature\Entries;

use App\Modules\Entries\Models\Entry;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use RuntimeException;
use Tests\Concerns\CreatesFinancialData;
use Tests\Concerns\UsesBrowserSession;
use Tests\TestCase;

final class RecurrenceLimitsTest extends TestCase
{
    use CreatesFinancialData, RefreshDatabase, UsesBrowserSession;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now('America/Sao_Paulo')->setDate(2026, 6, 15)->setTime(12, 0));
    }

    public function test_a_series_cannot_start_more_than_ten_years_before_today(): void
    {
        $this->signIn('first@example.test');
        $fields = $this->series($this->account(), '2016-06-14');

        $this->postJson('/api/recurrences', $fields)->assertUnprocessable()->assertJsonValidationErrors('start_date');
        $this->postJson('/api/recurrences', [...$fields, 'start_date' => '2016-06-15'])->assertCreated();
        $this->assertDatabaseCount('recurring_series', 1);
    }

    public function test_editing_a_series_keeps_its_original_start_even_when_it_is_older_than_the_window(): void
    {
        $this->signIn('first@example.test');
        $fields = $this->series($this->account(), '2016-06-15');
        $series = $this->postJson('/api/recurrences', $fields)->assertCreated()->json('data.id');
        $this->travelTo(now('America/Sao_Paulo')->setDate(2027, 6, 15)->setTime(12, 0));
        $this->postJson('/api/cash-flow/prepare', ['month' => '2027-06'])->assertOk();
        $edit = ['action' => 'edit', 'replacement' => [...$fields, 'description' => 'Renamed subscription']];

        $token = $this->postJson("/api/recurrences/{$series}/preview", $edit)->assertOk()->json('data.token');
        $this->patchJson("/api/recurrences/{$series}", [...$edit, 'token' => $token])->assertOk()->assertJsonPath('data.description', 'Renamed subscription');
    }

    public function test_the_oldest_allowed_weekly_series_is_prepared_completely_in_one_call(): void
    {
        $this->signIn('first@example.test');
        $series = $this->postJson('/api/recurrences', $this->series($this->account(), '2016-06-15'))->assertCreated()->json('data.id');
        $end = CarbonImmutable::parse('2026-06-30');
        $count = intdiv((int) CarbonImmutable::parse('2016-06-15')->diffInDays($end), 7) + 1;
        $this->assertGreaterThan(400, $count, 'The series must exceed what one batch used to generate.');

        $this->postJson('/api/cash-flow/prepare', ['month' => '2026-06'])->assertOk()->assertJsonPath('data.complete', true);
        $this->assertDatabaseCount('entries', $count);

        // Preparing again is idempotent.
        $this->postJson('/api/cash-flow/prepare', ['month' => '2026-06'])->assertOk();
        $this->assertDatabaseCount('entries', $count);
        $this->assertDatabaseCount('recurring_occurrences', $count);
        $this->assertDatabaseHas('recurring_series', [
            'id' => $series, 'next_date' => CarbonImmutable::parse('2016-06-15')->addWeeks($count)->toDateString(),
        ]);
        $this->getJson('/api/cash-flow/summary?month=2026-06')->assertOk();
    }

    public function test_a_preparation_beyond_the_request_limit_keeps_its_progress_and_refuses_projections_until_complete(): void
    {
        $this->signIn('first@example.test');
        $account = $this->account();
        foreach ([1, 2] as $_) {
            $this->postJson('/api/recurrences', $this->series($account, '2016-06-15'))->assertCreated();
        }
        $perSeries = intdiv((int) CarbonImmutable::parse('2016-06-15')->diffInDays(CarbonImmutable::parse('2026-06-30')), 7) + 1;
        $this->assertGreaterThan(1000, $perSeries * 2);

        $this->postJson('/api/cash-flow/prepare', ['month' => '2026-06'])->assertOk()->assertJsonPath('data.complete', false);
        $this->assertDatabaseCount('entries', 1000);
        $this->getJson('/api/cash-flow/summary?month=2026-06')->assertUnprocessable()->assertJsonPath('code', 'projection_not_prepared');

        $this->postJson('/api/cash-flow/prepare', ['month' => '2026-06'])->assertOk()->assertJsonPath('data.complete', true);
        $this->assertDatabaseCount('entries', $perSeries * 2);
        $this->getJson('/api/cash-flow/summary?month=2026-06')->assertOk();
    }

    public function test_a_failure_while_preparing_leaves_no_occurrence_behind(): void
    {
        $this->signIn('first@example.test');
        Exceptions::fake();
        $series = $this->postJson('/api/recurrences', [...$this->series($this->account(), '2026-01-31'), 'frequency' => 'monthly'])
            ->assertCreated()->json('data.id');

        $created = 0;
        Event::listen('eloquent.created: '.Entry::class, function () use (&$created): void {
            if (++$created === 3) {
                throw new RuntimeException('Simulated failure in the middle of the preparation.');
            }
        });
        $this->postJson('/api/cash-flow/prepare', ['month' => '2026-06'])->assertInternalServerError();

        $this->assertDatabaseCount('entries', 0);
        $this->assertDatabaseCount('recurring_occurrences', 0);
        $this->assertDatabaseHas('recurring_series', ['id' => $series, 'next_date' => '2026-01-31', 'resolved_through' => null]);
        $this->getJson('/api/cash-flow/summary?month=2026-06')->assertUnprocessable()->assertJsonPath('code', 'projection_not_prepared');

        Exceptions::assertReported(fn (RuntimeException $exception) => str_contains($exception->getMessage(), 'Simulated failure'));
        Event::forget('eloquent.created: '.Entry::class);
        $this->postJson('/api/cash-flow/prepare', ['month' => '2026-06'])->assertOk();
        $this->assertDatabaseCount('entries', 6);
        $this->getJson('/api/cash-flow/summary?month=2026-06')->assertOk();
    }

    /** @return array<string, mixed> */
    private function series(int $account, string $start): array
    {
        return [
            'account_id' => $account, 'category_id' => $this->category('expense'), 'type' => 'expense', 'frequency' => 'weekly',
            'start_date' => $start, 'amount' => '1.00', 'description' => 'Subscription',
        ];
    }
}
