<?php

namespace App\Modules\Entries\PublicApi;

use App\Modules\Entries\Models\Entry;
use App\Modules\Entries\Models\InstallmentPlan;
use App\Modules\Entries\Models\RecurringSeries;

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

        $series = RecurringSeries::forOwner($userId)->whereIn('account_id', $accountIds)
            ->groupBy('account_id')->select('account_id')
            ->selectRaw('MAX(next_date IS NOT NULL) AS pending')->toBase()->get();
        foreach ($series as $row) {
            $id = (int) $row->account_id;
            $facts[$id] ??= ['linked' => true, 'pending' => false, 'total' => '0.00'];
            $facts[$id]['pending'] = $facts[$id]['pending'] || (bool) $row->pending;
        }

        $plans = InstallmentPlan::forOwner($userId)->whereIn('account_id', $accountIds)
            ->distinct()->pluck('account_id');
        foreach ($plans as $accountId) {
            $id = (int) $accountId;
            $facts[$id] ??= ['linked' => true, 'pending' => false, 'total' => '0.00'];
        }

        return $facts;
    }
}
