<?php

namespace App\Modules\Entries\Schedules;

use App\Modules\Entries\Models\Entry;
use App\Modules\Entries\Models\RecurringSeries;
use App\Modules\Entries\PublicApi\Entries;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

final class Recurrences
{
    public function __construct(private readonly Entries $entries) {}

    /** @return int How many scheduled dates were resolved. */
    public function resolve(RecurringSeries $series, int|string $userId, string $through, ?int $limit = null): int
    {
        $date = $series->next_date;
        $resolved = $series->resolved_through;
        $count = 0;
        while ($date !== null && $date <= $through && ($limit === null || $count < $limit)) {
            $resolved = max($date, $resolved ?? $date);
            $count++;
            $slot = DB::table('recurring_occurrences')->where(['series_id' => $series->id, 'scheduled_date' => $date]);
            if (! $slot->exists()) {
                $entry = $this->entries->save($userId, $series->type, [
                    'account_id' => $series->account_id,
                    'category_id' => $series->category_id,
                    'description' => $series->description,
                    'amount' => $series->amount,
                    'expected_date' => $date,
                ], null);
                DB::table('recurring_occurrences')->insert([
                    'series_id' => $series->id, 'scheduled_date' => $date, 'entry_id' => $entry['id'],
                ]);
            }

            $tomorrow = CarbonImmutable::parse($date, 'UTC')->addDay();
            $date = $tomorrow->year > 9999 ? null : ScheduleDates::firstOnOrAfter(
                $series->start_date, $series->frequency, $tomorrow->toDateString(),
            );
            if ($date !== null && $series->end_date !== null && $date > $series->end_date) {
                $date = null;
            }
        }
        $series->next_date = $date;
        $series->resolved_through = $resolved;
        $series->save();

        return $count;
    }

    /** @return Builder<Entry> */
    public function occurrences(RecurringSeries $series): Builder
    {
        return Entry::whereIn('id', DB::table('recurring_occurrences')->where('series_id', $series->id)->select('entry_id'));
    }

    /** @return Collection<int, Entry> */
    public function affected(RecurringSeries $series, string $today, bool $lock): Collection
    {
        $query = $this->occurrences($series)->whereNull('actual_date')->where('expected_date', '>=', $today)->orderBy('id');

        return ($lock ? $query->lockForUpdate() : $query)->get();
    }

    /** @param Collection<int, Entry> $affected */
    public function preview(RecurringSeries $series, Collection $affected, string $today, ?array $replacement): array
    {
        $details = [
            'effective_date' => $today,
            'current_schedule' => [
                'frequency' => $series->frequency,
                'start_date' => $series->start_date,
                'end_date' => $series->end_date,
                'next_unresolved_date' => $series->next_date,
            ],
            'replacement' => $replacement,
            'affected' => $affected->map($this->entries->entryData(...))->all(),
        ];

        return [...$details, 'token' => hash('sha256', json_encode([$series->id, $series->revision, $details], JSON_THROW_ON_ERROR))];
    }

    /** @param Collection<int, Entry> $affected */
    public function replace(RecurringSeries $series, int|string $userId, Collection $affected, string $today, ?array $replacement): void
    {
        $horizon = $series->resolved_through;
        $yesterday = CarbonImmutable::parse($today, 'UTC')->subDay()->toDateString();
        $this->resolve($series, $userId, $yesterday);

        // Keep individual deletion markers. Slots removed by a schedule change can be generated again.
        DB::table('recurring_occurrences')->where('series_id', $series->id)->whereIn('entry_id', $affected->modelKeys())->delete();
        Entry::whereKey($affected->modelKeys())->delete();

        $series->revision++;
        $series->next_date = null;
        if ($replacement === null) {
            $series->cancelled = true;
        } else {
            $series->fill($replacement);
            $next = ScheduleDates::firstOnOrAfter($series->start_date, $series->frequency, $today);
            if ($next !== null && ($series->end_date === null || $next <= $series->end_date)) {
                $series->next_date = $next;
            }
        }
        $series->save();

        if ($replacement !== null && $horizon !== null && $horizon >= $today) {
            $this->resolve($series, $userId, $horizon);
        }
    }
}
