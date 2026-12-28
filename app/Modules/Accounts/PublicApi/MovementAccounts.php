<?php

namespace App\Modules\Accounts\PublicApi;

use App\Modules\Accounts\AccountMovements;
use App\Modules\Accounts\Models\Account;
use App\Modules\Entries\PublicApi\EntryAccounts;
use App\Support\BusinessDate;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Validation\ValidationException;

final class MovementAccounts implements EntryAccounts
{
    public function __construct(private readonly AccountMovements $movements) {}

    public function lockActive(int|string $userId, array $accountIds): void
    {
        $accounts = Account::forOwner($userId)
            ->whereKey($accountIds)
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        if ($accounts->count() !== count(array_unique($accountIds)) || $accounts->contains('archived', true)) {
            throw ValidationException::withMessages(['account_id' => 'Choose an active account you own. Reactivate any archived account before changing its entries.']);
        }
    }

    public function requireCreditCard(int|string $userId, int $accountId): void
    {
        if (! Account::forOwner($userId)->whereKey($accountId)->where('has_credit_card', true)->exists()) {
            throw ValidationException::withMessages(['payment_method' => 'This account has no credit card. Choose another account or payment method.']);
        }
    }

    public function confirmBalanceChanges(int|string $userId, array $changes, array $confirmed): void
    {
        if ($changes === []) {
            return;
        }

        $accounts = Account::forOwner($userId)->whereKey(array_keys($changes))->get()->keyBy('id');
        $facts = $this->movements->forAccounts($userId, array_keys($changes), BusinessDate::today());

        $negative = [];
        foreach ($changes as $accountId => $change) {
            $balance = $accounts[$accountId]->balanceWith($facts[$accountId]['total'] ?? '0.00')->plus($change);
            if ($change->isNegative() && $balance->isNegative()) {
                $negative[$accountId] = (string) $balance;
            }
        }

        if (array_filter($negative, fn (string $amount, int $id) => ($confirmed[$id] ?? null) !== $amount, ARRAY_FILTER_USE_BOTH) === []) {
            return;
        }

        throw new HttpResponseException(response()->json([
            'message' => 'Confirm the resulting negative account balances before saving this change.',
            'code' => 'negative_balance',
            'resulting_balances' => (object) $negative,
            // Kept for clients that confirm a single account.
            ...(count($negative) === 1 ? ['resulting_balance' => reset($negative)] : []),
        ], 422));
    }
}
