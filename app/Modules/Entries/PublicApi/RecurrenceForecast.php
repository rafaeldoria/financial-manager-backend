<?php

namespace App\Modules\Entries\PublicApi;

use App\Modules\Entries\Models\RecurringSeries;
use App\Modules\Entries\Schedules\Recurrences;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class RecurrenceForecast
{
    private const LIMIT_PER_SERIES = 400;

    public function __construct(private readonly Recurrences $recurrences) {}

    /**
     * Persists the owner's recurring occurrences up to the date, reusing the idempotent series generation.
     * Series on archived accounts generate nothing until the account is reactivated.
     *
     * @param  Closure(int|string, list<int>): void  $lockAccounts
     */
    public function prepare(int|string $userId, string $through, Closure $lockAccounts): void
    {
        DB::transaction(function () use ($userId, $through, $lockAccounts): void {
            $due = RecurringSeries::forOwner($userId)->where('cancelled', false)
                ->whereNotNull('next_date')->where('next_date', '<=', $through)->orderBy('id')->pluck('id');

            foreach ($due as $id) {
                $series = RecurringSeries::forOwner($userId)->lockForUpdate()->find($id);
                if ($series === null || $series->next_date === null || $series->next_date > $through) {
                    continue;
                }
                try {
                    $lockAccounts($userId, [$series->account_id]);
                } catch (ValidationException) {
                    continue;
                }
                $this->recurrences->resolve($series, $userId, $through, limit: self::LIMIT_PER_SERIES);
                if ($series->next_date !== null && $series->next_date <= $through) {
                    throw ValidationException::withMessages(['month' => 'This period is too far ahead to project.']);
                }
            }
        }, 3);
    }
}
