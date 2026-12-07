<?php

namespace App\Modules\Accounts\PublicApi;

use App\Modules\Accounts\AccountMovements;
use App\Modules\Accounts\Models\Account;
use Brick\Math\BigDecimal;
use Illuminate\Validation\ValidationException;

final class MovementAccounts
{
    public function __construct(private readonly AccountMovements $movements) {}

    /** @param list<int> $accountIds */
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

    public function balanceAfterPayment(int|string $userId, int $accountId, string $amount, string $previousAmount, string $today): BigDecimal
    {
        $account = Account::forOwner($userId)->lockForUpdate()->findOrFail($accountId);
        $facts = $this->movements->forAccounts($userId, [$accountId], $today);

        return $account->balanceWith($facts[$accountId]['total'] ?? '0.00')->plus($previousAmount)->minus($amount);
    }
}
