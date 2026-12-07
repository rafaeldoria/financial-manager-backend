<?php

namespace App\Modules\Entries\PublicApi;

use App\Modules\Entries\Models\Category;
use App\Modules\Entries\Models\Entry;
use Brick\Math\BigDecimal;

final class EntryMovements
{
    public function __construct(private readonly Entries $entries) {}

    /**
     * Entries dated inside the inclusive period: pending ones by expected date, completed ones by actual date.
     *
     * @param  array{account_id?: int, category_id?: int, type?: string, search?: string}  $filters
     * @return list<array<string, mixed>>
     */
    public function inPeriod(int|string $userId, string $from, string $to, array $filters = []): array
    {
        $query = Entry::query()->where('entries.user_id', $userId);
        if (isset($filters['account_id'])) {
            $query->where('entries.account_id', $filters['account_id']);
        }
        if (isset($filters['category_id'])) {
            $query->where('entries.category_id', $filters['category_id']);
        }
        if (isset($filters['type'])) {
            $query->where('entries.type', $filters['type']);
        }
        if (isset($filters['search'])) {
            $query->where('entries.description', 'like', '%'.addcslashes($filters['search'], '\\%_').'%');
        }

        return $query
            ->join('categories', 'categories.id', '=', 'entries.category_id')
            ->whereRaw('COALESCE(entries.actual_date, entries.expected_date) BETWEEN ? AND ?', [$from, $to])
            ->select('entries.*', 'categories.name as category_name')
            ->get()
            ->map(fn (Entry $entry): array => [
                ...$this->entries->entryData($entry),
                'kind' => $entry->type,
                'category_name' => $entry->getAttribute('category_name'),
                'date' => $entry->actual_date ?? $entry->expected_date,
            ])
            ->all();
    }

    /**
     * Exact income and expense sums for one period, split by how they enter the monthly figures.
     *
     * @return array<string, string>
     */
    public function totals(int|string $userId, string $from, string $to, string $today, ?int $accountId = null): array
    {
        $sum = fn (string $type, string $condition): string => "COALESCE(SUM(CASE WHEN type = '{$type}' AND {$condition} THEN amount ELSE 0 END), 0)";
        $completed = 'actual_date IS NOT NULL AND actual_date BETWEEN ? AND ?';
        $pending = 'actual_date IS NULL AND expected_date BETWEEN ? AND ?';

        $row = Entry::forOwner($userId)->when($accountId !== null, fn ($query) => $query->where('account_id', $accountId))->toBase()->selectRaw(implode(', ', [
            $sum('income', $completed).' AS completed_income',
            $sum('expense', $completed).' AS completed_expense',
            $sum('income', $pending).' AS pending_income',
            $sum('expense', $pending).' AS pending_expense',
            $sum('income', 'actual_date IS NULL AND expected_date < ?').' AS overdue_income',
            $sum('expense', 'actual_date IS NULL AND expected_date < ?').' AS overdue_expense',
            $sum('income', 'actual_date IS NULL AND expected_date <= ?').' AS open_income',
            $sum('expense', 'actual_date IS NULL AND expected_date <= ?').' AS open_expense',
            $sum('income', 'actual_date < ?').' AS before_income',
            $sum('expense', 'actual_date < ?').' AS before_expense',
        ]), [$from, $to, $from, $to, $from, $to, $from, $to, $today, $today, $to, $to, $from, $from])->first();

        return array_map(fn ($value): string => (string) BigDecimal::of((string) $value)->toScale(2), (array) $row);
    }

    public function categoryVisibleTo(int|string $userId, int $categoryId): bool
    {
        return Category::visibleTo($userId)->whereKey($categoryId)->exists();
    }
}
