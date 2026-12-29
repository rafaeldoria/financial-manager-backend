<?php

namespace App\Modules\Entries\Schedules;

use App\Modules\Entries\Models\Entry;
use App\Modules\Entries\PublicApi\Entries;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;

/**
 * Monthly copies of one credit card expense. The copies are ordinary pending expenses: nothing links them to the
 * original or to each other, so each one is edited and deleted on its own.
 */
final class Repetitions
{
    public const int MAX = 120;

    public function __construct(private readonly Entries $entries) {}

    /**
     * What repeating the expense would create. The token identifies exactly this outcome, so a confirmation made
     * on an outdated preview can be refused.
     *
     * @param  array<string, mixed>  $source  The expense as `Entries` returns it.
     * @return array{count: int, amount: string, total_amount: string, occurrences: list<array{due_date: string, already_recorded: bool}>, token: string}
     */
    public function preview(int|string $userId, array $source, int $count): array
    {
        if (! $source['is_credit_card']) {
            throw ValidationException::withMessages(['entry' => 'Only credit card expenses can be repeated.']);
        }

        $dates = $this->dueDates($source['expected_date'], $count);
        $copied = [
            'account_id' => $source['account_id'],
            'category_id' => $source['category_id'],
            'amount' => $source['amount'],
            'description' => $source['description'],
            'purchase_date' => $source['purchase_date'],
        ];
        // A repetition made before, so that repeating again never duplicates an expense unnoticed.
        $recorded = Entry::forOwner($userId)->where(['type' => 'expense', 'is_credit_card' => true, ...$copied])
            ->whereIn('expected_date', $dates)->pluck('expected_date')->all();
        $occurrences = array_map(fn (string $date) => ['due_date' => $date, 'already_recorded' => in_array($date, $recorded, true)], $dates);

        return [
            'count' => $count,
            'amount' => $source['amount'],
            'total_amount' => (string) BigDecimal::of($source['amount'])->multipliedBy($count),
            'occurrences' => $occurrences,
            'token' => hash('sha256', json_encode([$source['id'], $copied, $occurrences], JSON_THROW_ON_ERROR)),
        ];
    }

    /**
     * Creates one pending expense per due date. Call it inside a transaction, after locking the accounts.
     *
     * @param  array<string, mixed>  $source  The expense as `Entries` returns it.
     * @param  list<array{due_date: string}>  $occurrences
     */
    public function create(int|string $userId, array $source, array $occurrences): void
    {
        foreach ($occurrences as ['due_date' => $date]) {
            $this->entries->save($userId, 'expense', [
                'account_id' => $source['account_id'],
                'category_id' => $source['category_id'],
                'amount' => $source['amount'],
                'description' => $source['description'],
                'expected_date' => $date,
                'is_credit_card' => true,
                'purchase_date' => $source['purchase_date'],
            ], null);
        }
    }

    /**
     * One date in each month after the original due date, on its day or else on the last day of a shorter month.
     * Every date counts from the original, so a short month does not move the ones after it.
     *
     * @return list<string>
     */
    private function dueDates(string $expectedDate, int $count): array
    {
        $original = CarbonImmutable::parse($expectedDate, 'UTC');
        if ($original->addMonthsNoOverflow($count)->year > 9999) {
            throw ValidationException::withMessages(['count' => 'The repetitions would pass the year 9999. Repeat fewer times.']);
        }

        return array_map(fn (int $month) => $original->addMonthsNoOverflow($month)->toDateString(), range(1, $count));
    }
}
