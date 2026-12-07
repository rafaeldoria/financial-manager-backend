<?php

namespace Tests\Feature\Entries;

use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\CreatesFinancialData;
use Tests\Concerns\UsesBrowserSession;
use Tests\TestCase;

final class NegativeBalanceCorrectionsTest extends TestCase
{
    use CreatesFinancialData, RefreshDatabase, UsesBrowserSession;

    private int $wallet;

    private int $spare;

    private int $income;

    private int $incomeCategory;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now('America/Sao_Paulo')->setDate(2026, 12, 8)->setTime(13, 0));
        $this->signIn('owner@example.test');

        // Received 50.00 and paid 30.00 leave 20.00, so losing the income leaves a negative balance.
        $this->wallet = $this->account('0.00');
        $this->spare = $this->account('0.00');
        $this->incomeCategory = $this->category('income');
        $this->income = $this->entry('income', $this->wallet, $this->incomeCategory, '50.00', '2026-12-01', '2026-12-01');
        $this->entry('expenses', $this->wallet, $this->category('expense'), '30.00', '2026-12-02', '2026-12-02');
        $this->assertBalance($this->wallet, '20.00');
    }

    /**
     * @param  array<string, mixed>  $change
     */
    #[DataProvider('corrections')]
    public function test_a_correction_that_leaves_a_negative_balance_needs_the_exact_confirmation(string $method, array $change, string $resulting, string $style): void
    {
        $change = $this->resolve($change);
        $url = '/api/income/'.$this->income;
        $before = $this->getJson($url)->json('data');

        $this->json($method, $url, $change)->assertUnprocessable()
            ->assertJsonPath('code', 'negative_balance')
            ->assertJsonPath('resulting_balances.'.$this->wallet, $resulting)
            ->assertJsonPath('resulting_balance', $resulting);
        $this->json($method, $url, [...$change, ...$this->confirmation($style, '-0.01')])->assertUnprocessable()->assertJsonPath('code', 'negative_balance');
        $this->assertDatabaseCount('entries', 2);
        $this->assertBalance($this->wallet, '20.00');

        $this->json($method, $url, [...$change, ...$this->confirmation($style, $resulting)])->assertSuccessful();
        $this->assertBalance($this->wallet, $resulting);
    }

    /** @return iterable<string, array{string, array<string, mixed>, string, string}> */
    public static function corrections(): iterable
    {
        yield 'deleting the received income' => ['DELETE', ['confirmed' => true], '-30.00', 'map'];
        yield 'lowering the received amount' => ['PATCH', ['amount' => '10.00'], '-20.00', 'single'];
        yield 'reverting the income to pending' => ['PATCH', ['status' => 'pending'], '-30.00', 'single'];
        yield 'moving the income to another account' => ['PATCH', ['account_id' => 'spare'], '-30.00', 'map'];
    }

    public function test_corrections_that_do_not_leave_a_negative_balance_need_no_confirmation(): void
    {
        $url = '/api/income/'.$this->income;

        $this->patchJson($url, $this->incomeFields(['amount' => '45.00']))->assertOk();
        $this->assertBalance($this->wallet, '15.00');
        $this->patchJson($url, $this->incomeFields(['amount' => '60.00']))->assertOk();
        $this->assertBalance($this->wallet, '30.00');

        // Deleting now leaves -30.00, so it needs the confirmation. Afterwards, raising the balance needs none.
        $this->deleteJson($url, ['confirmed' => true, 'confirmed_balances' => [$this->wallet => '-30.00']])->assertNoContent();
        $this->assertBalance($this->wallet, '-30.00');
        $this->postJson('/api/income', $this->incomeFields(['status' => 'received']))->assertCreated();
        $this->assertBalance($this->wallet, '20.00');
    }

    public function test_a_confirmation_for_another_account_does_not_cover_the_negative_one(): void
    {
        $this->deleteJson('/api/income/'.$this->income, ['confirmed' => true, 'confirmed_balances' => [$this->spare => '-30.00']])
            ->assertUnprocessable()->assertJsonPath('code', 'negative_balance');

        $this->assertDatabaseCount('entries', 2);
    }

    /** @return array<string, mixed> */
    private function incomeFields(array $overrides = []): array
    {
        return [
            'description' => 'Salary', 'amount' => '50.00', 'expected_date' => '2026-12-01', 'account_id' => $this->wallet,
            'category_id' => $this->incomeCategory, 'status' => 'received', 'actual_date' => '2026-12-01', ...$overrides,
        ];
    }

    /**
     * @param  array<string, mixed>  $change
     * @return array<string, mixed>
     */
    private function resolve(array $change): array
    {
        if (isset($change['confirmed'])) {
            return $change;
        }

        return $this->incomeFields(array_map(fn ($value) => $value === 'spare' ? $this->spare : $value, $change));
    }

    /** @return array<string, mixed> */
    private function confirmation(string $style, string $balance): array
    {
        return $style === 'map' ? ['confirmed_balances' => [$this->wallet => $balance]] : ['confirmed_balance' => $balance];
    }
}
