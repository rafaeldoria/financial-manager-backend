<?php

namespace Tests\Unit;

use App\Modules\Entries\PublicApi\Entries;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class EntryBalanceChangesTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now('America/Sao_Paulo')->setDate(2026, 12, 8)->setTime(13, 0));
    }

    /**
     * @param  array<string, mixed>|null  $original
     * @param  array<string, mixed>|null  $replacement
     * @param  array<int, string>  $expected
     */
    #[DataProvider('changes')]
    public function test_only_settled_entries_change_account_balances(string $type, ?array $original, ?array $replacement, array $expected): void
    {
        $changes = (new Entries)->balanceChanges($type, $original, $replacement);

        $this->assertSame($expected, array_map(strval(...), $changes));
    }

    /** @return iterable<string, array{string, ?array<string, mixed>, ?array<string, mixed>, array<int, string>}> */
    public static function changes(): iterable
    {
        $settled = fn (int $account, string $amount): array => ['account_id' => $account, 'amount' => $amount, 'actual_date' => '2026-12-01'];
        $pending = fn (int $account, string $amount): array => ['account_id' => $account, 'amount' => $amount, 'actual_date' => null];

        yield 'paying a new expense' => ['expense', null, $settled(1, '10.00'), [1 => '-10.00']];
        yield 'receiving a new income' => ['income', null, $settled(1, '10.00'), [1 => '10.00']];
        yield 'a pending entry has no effect' => ['expense', null, $pending(1, '10.00'), []];
        yield 'deleting a paid expense returns the money' => ['expense', $settled(1, '10.00'), null, [1 => '10.00']];
        yield 'deleting a received income removes the money' => ['income', $settled(1, '10.00'), null, [1 => '-10.00']];
        yield 'deleting a pending income has no effect' => ['income', $pending(1, '10.00'), null, []];
        yield 'lowering a paid expense' => ['expense', $settled(1, '10.00'), $settled(1, '4.00'), [1 => '6.00']];
        yield 'lowering a received income' => ['income', $settled(1, '10.00'), $settled(1, '4.00'), [1 => '-6.00']];
        yield 'reverting a received income to pending' => ['income', $settled(1, '10.00'), $pending(1, '10.00'), [1 => '-10.00']];
        yield 'settling a pending expense' => ['expense', $pending(1, '10.00'), $settled(1, '10.00'), [1 => '-10.00']];
        yield 'moving a received income to another account' => ['income', $settled(1, '10.00'), $settled(2, '10.00'), [1 => '-10.00', 2 => '10.00']];
        yield 'moving a paid expense to another account' => ['expense', $settled(1, '10.00'), $settled(2, '10.00'), [1 => '10.00', 2 => '-10.00']];
        yield 'an unchanged settled entry nets to zero' => ['income', $settled(1, '10.00'), $settled(1, '10.00'), [1 => '0.00']];
        yield 'a payment dated after today has no effect' => ['expense', null, ['account_id' => 1, 'amount' => '10.00', 'actual_date' => '2026-12-09'], []];
    }
}
