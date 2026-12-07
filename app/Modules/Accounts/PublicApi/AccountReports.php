<?php

namespace App\Modules\Accounts\PublicApi;

use App\Modules\Accounts\AccountMovements;
use App\Modules\Accounts\Models\Account;
use App\Modules\Accounts\Models\Transfer;
use Brick\Math\BigDecimal;

final class AccountReports
{
    public function __construct(private readonly AccountMovements $movements) {}

    /** @return array<int, array{name: string, archived: bool}> */
    public function labels(int|string $userId): array
    {
        $labels = [];
        foreach (Account::forOwner($userId)->get(['id', 'name', 'archived']) as $account) {
            $labels[$account->getKey()] = ['name' => $account->name, 'archived' => $account->archived];
        }

        return $labels;
    }

    /** @return list<array<string, mixed>> */
    public function transfersInPeriod(int|string $userId, string $from, string $to): array
    {
        return Transfer::forOwner($userId)->whereBetween('operation_date', [$from, $to])->get()
            ->map(fn (Transfer $transfer): array => [
                'kind' => 'transfer',
                'id' => $transfer->getKey(),
                'amount' => $transfer->amount,
                'source_account_id' => $transfer->source_account_id,
                'destination_account_id' => $transfer->destination_account_id,
                'date' => $transfer->operation_date,
            ])->all();
    }

    /**
     * Opening balances of accounts that already existed before the period, and of those created during it.
     * Transfers net to zero across the user's accounts, so they never appear in consolidated figures.
     *
     * @return array{opening: string, created_in_period: string}
     */
    public function openingBalances(int|string $userId, string $from, string $to): array
    {
        $opening = BigDecimal::zero();
        $created = BigDecimal::zero();
        foreach (Account::forOwner($userId)->get(['opening_balance', 'created_at']) as $account) {
            $date = $account->created_at->copy()->timezone(config('app.timezone'))->toDateString();
            if ($date < $from) {
                $opening = $opening->plus($account->opening_balance);
            } elseif ($date <= $to) {
                $created = $created->plus($account->opening_balance);
            }
        }

        return ['opening' => (string) $opening->toScale(2), 'created_in_period' => (string) $created->toScale(2)];
    }

    /** Sum of every account's current balance, archived accounts included. */
    public function currentBalance(int|string $userId, string $today): string
    {
        $accounts = Account::forOwner($userId)->get();
        $facts = $this->movements->forAccounts($userId, $accounts->modelKeys(), $today);
        $total = BigDecimal::zero();
        foreach ($accounts as $account) {
            $total = $total->plus($account->balanceWith($facts[$account->getKey()]['total'] ?? '0.00'));
        }

        return (string) $total->toScale(2);
    }
}
