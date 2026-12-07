<?php

namespace Tests\Feature\Reporting;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesFinancialData;
use Tests\Concerns\UsesBrowserSession;
use Tests\TestCase;

final class ProjectionPreparationTest extends TestCase
{
    use CreatesFinancialData, RefreshDatabase, UsesBrowserSession;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now('America/Sao_Paulo')->setDate(2026, 6, 15)->setTime(12, 0));
    }

    public function test_a_projection_is_refused_until_the_due_occurrences_are_prepared(): void
    {
        $this->signIn('first@example.test');
        $scheduled = $this->account('100.00');
        $plain = $this->account('50.00');
        $this->monthlySeries($scheduled, '2026-06-01');
        $unprepared = ['code' => 'projection_not_prepared'];

        foreach (['/api/cash-flow/summary?month=2026-06', '/api/cash-flow/summary?month=2026-07', '/api/dashboard/summary'] as $url) {
            $this->getJson($url)->assertUnprocessable()->assertJsonPath('code', 'projection_not_prepared')->assertJsonMissingPath('data');
        }
        // Only the account being projected matters, and nothing is due before the series starts.
        $this->getJson('/api/cash-flow/summary?month=2026-06&account_id='.$scheduled)->assertUnprocessable()->assertJson($unprepared);
        $this->getJson('/api/cash-flow/summary?month=2026-06&account_id='.$plain)->assertOk()->assertJsonPath('data.projected_balance', '50.00');
        $this->getJson('/api/cash-flow/summary?month=2026-05')->assertOk();

        $this->postJson('/api/cash-flow/prepare', ['month' => '2026-06'])->assertOk();
        $this->getJson('/api/cash-flow/summary?month=2026-06')->assertOk()->assertJsonPath('data.projected_balance', '140.00');
        $this->getJson('/api/dashboard/summary')->assertOk()->assertJsonPath('data.projected_balance', '140.00');
        // Preparing June does not cover July.
        $this->getJson('/api/cash-flow/summary?month=2026-07')->assertUnprocessable()->assertJson($unprepared);

        $this->postJson('/api/cash-flow/prepare', ['month' => '2026-07'])->assertOk();
        $this->getJson('/api/cash-flow/summary?month=2026-07')->assertOk()->assertJsonPath('data.projected_balance', '130.00');
    }

    public function test_a_series_that_has_ended_stops_blocking_once_its_last_occurrence_is_prepared(): void
    {
        $this->signIn('first@example.test');
        $account = $this->account('100.00');
        $this->monthlySeries($account, '2026-05-01', '2026-05-31');

        $this->getJson('/api/cash-flow/summary?month=2026-06')->assertUnprocessable();
        $this->postJson('/api/cash-flow/prepare', ['month' => '2026-05'])->assertOk();

        $this->getJson('/api/cash-flow/summary?month=2026-06')->assertOk()->assertJsonPath('data.projected_balance', '90.00');
    }

    public function test_another_users_unprepared_schedule_never_blocks_a_projection(): void
    {
        $this->signIn('first@example.test');
        $own = $this->account('10.00');

        $this->signIn('second@example.test');
        $this->monthlySeries($this->account('500.00'), '2026-06-01');
        $this->getJson('/api/dashboard/summary')->assertUnprocessable();

        $this->signIn('first@example.test');
        $this->getJson('/api/dashboard/summary')->assertOk()->assertJsonPath('data.projected_balance', '10.00');
        $this->getJson('/api/cash-flow/summary?month=2026-06&account_id='.$own)->assertOk();
    }

    private function monthlySeries(int $account, string $start, ?string $end = null): void
    {
        $this->postJson('/api/recurrences', [
            'account_id' => $account, 'category_id' => $this->category('expense'), 'type' => 'expense', 'frequency' => 'monthly',
            'start_date' => $start, 'end_date' => $end, 'amount' => '10.00', 'description' => 'Rent',
        ])->assertCreated();
    }
}
