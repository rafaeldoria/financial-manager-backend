<?php

namespace App\Modules\Entries\PublicApi;

use App\Modules\Entries\Models\Entry;

final class EntryFacts
{
    /**
     * @param  list<int>  $accountIds
     * @return array<int, array{linked: true, pending: bool, total: string}>
     */
    public function forAccounts(int|string $userId, array $accountIds, string $today): array
    {
        $rows = Entry::forOwner($userId)
            ->whereIn('account_id', $accountIds)
            ->groupBy('account_id')
            ->select('account_id')
            ->selectRaw('MAX(actual_date IS NULL) AS pending')
            ->selectRaw("SUM(CASE WHEN actual_date <= ? THEN CASE WHEN type = 'expense' THEN -amount ELSE amount END ELSE 0 END) AS total", [$today])
            ->toBase()
            ->get();

        $facts = [];
        foreach ($rows as $row) {
            $facts[(int) $row->account_id] = [
                'linked' => true,
                'pending' => (bool) $row->pending,
                'total' => (string) $row->total,
            ];
        }

        return $facts;
    }
}
