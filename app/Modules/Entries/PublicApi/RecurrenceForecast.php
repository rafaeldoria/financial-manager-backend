<?php

namespace App\Modules\Entries\PublicApi;

use App\Modules\Entries\Models\RecurringSeries;
use App\Modules\Entries\Schedules\Recurrences;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class RecurrenceForecast
{
    /** Scheduled dates one preparation resolves at most, so a request stays bounded. */
    private const MAX_OCCURRENCES_PER_PREPARATION = 1000;

    public function __construct(private readonly Recurrences $recurrences, private readonly EntryAccounts $accounts) {}

    /**
     * Persists the owner's recurring occurrences up to the date, reusing the idempotent series generation.
     * A failure leaves no occurrence behind. When the work exceeds the limit, the progress so far is kept and
     * false is returned: repeat until it returns true. Projections stay refused until then. Series on archived
     * accounts generate nothing until the account is reactivated.
     *
     * @return bool Whether every due occurrence through the date is now prepared.
     */
    public function prepare(int|string $userId, string $through): bool
    {
        DB::transaction(function () use ($userId, $through): void {
            $remaining = self::MAX_OCCURRENCES_PER_PREPARATION;
            $due = $this->unprepared($userId, $through)->orderBy('id')->pluck('id');

            foreach ($due as $id) {
                if ($remaining <= 0) {
                    break;
                }
                $series = RecurringSeries::forOwner($userId)->lockForUpdate()->find($id);
                if ($series === null || $series->next_date === null || $series->next_date > $through) {
                    continue;
                }
                try {
                    $this->accounts->lockActive($userId, [$series->account_id]);
                } catch (ValidationException) {
                    continue;
                }
                $remaining -= $this->recurrences->resolve($series, $userId, $through, $remaining);
            }
        }, 3);

        return ! $this->hasUnprepared($userId, $through);
    }

    /** Whether an active series still has occurrences through the date that were not prepared, for all accounts or one. */
    public function hasUnprepared(int|string $userId, string $through, ?int $accountId = null): bool
    {
        return $this->unprepared($userId, $through)->when($accountId !== null, fn ($query) => $query->where('account_id', $accountId))->exists();
    }

    /** @return Builder<RecurringSeries> */
    private function unprepared(int|string $userId, string $through)
    {
        return RecurringSeries::forOwner($userId)->where('cancelled', false)->whereNotNull('next_date')->where('next_date', '<=', $through);
    }
}
