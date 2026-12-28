<?php

namespace App\Modules\Entries\PublicApi;

use Brick\Math\BigDecimal;

/** What Entries needs from the owner of the accounts. Accounts implements it, so Entries never depends on Accounts. */
interface EntryAccounts
{
    /**
     * Locks the user's accounts and rejects any that is missing, foreign or archived.
     *
     * @param  list<int>  $accountIds
     */
    public function lockActive(int|string $userId, array $accountIds): void;

    /** Rejects the account unless the user owns it and it has a credit card. Call it after locking the account. */
    public function requireCreditCard(int|string $userId, int $accountId): void;

    /**
     * Rejects the change unless every account it would leave negative is confirmed with its exact resulting balance.
     * Call it after locking the accounts.
     *
     * @param  array<int, BigDecimal>  $changes  Balance change per account id.
     * @param  array<int|string, string>  $confirmed  Confirmed resulting balance per account id.
     */
    public function confirmBalanceChanges(int|string $userId, array $changes, array $confirmed): void;
}
