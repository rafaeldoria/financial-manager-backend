<?php

namespace App\Modules\Accounts;

use App\Modules\Accounts\Models\Transfer;
use App\Modules\Entries\PublicApi\EntryFacts;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\DB;

final class AccountMovements
{
    public function __construct(private readonly EntryFacts $entries) {}

    /**
     * @param  list<int>  $accountIds
     * @return array<int, array{pending: bool, total: string}>
     */
    public function forAccounts(int|string $userId, array $accountIds, string $today): array
    {
        if ($accountIds === []) {
            return [];
        }

        $facts = $this->entries->forAccounts($userId, $accountIds, $today);

        $outgoing = Transfer::forOwner($userId)->whereIn('source_account_id', $accountIds)
            ->selectRaw('source_account_id AS account_id, CASE WHEN operation_date <= ? THEN -amount ELSE 0 END AS effect', [$today]);
        $incoming = Transfer::forOwner($userId)->whereIn('destination_account_id', $accountIds)
            ->selectRaw('destination_account_id AS account_id, CASE WHEN operation_date <= ? THEN amount ELSE 0 END AS effect', [$today]);
        $transfers = DB::query()->fromSub($outgoing->unionAll($incoming), 'transfer_effects')
            ->select('account_id')->selectRaw('SUM(effect) AS total')->groupBy('account_id')->get();

        foreach ($transfers as $row) {
            $id = (int) $row->account_id;
            $facts[$id] = [
                'pending' => $facts[$id]['pending'] ?? false,
                'total' => (string) BigDecimal::of($facts[$id]['total'] ?? '0.00')->plus((string) $row->total),
            ];
        }

        return $facts;
    }
}
