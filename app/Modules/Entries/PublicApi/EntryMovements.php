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
     * @param  array{account_id?: int, category_id?: int, type?: string, search?: string, credit_card?: bool, purchase_from?: string, purchase_to?: string}  $filters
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
        if (! empty($filters['credit_card'])) {
            $query->where('entries.type', 'expense')->where('entries.is_credit_card', true);
        }
        if (isset($filters['search'])) {
            $query->descriptionContains($filters['search']);
        }

        return $query
            ->purchasedWithin($filters)
            ->join('categories', 'categories.id', '=', 'entries.category_id')
            ->datedBetween($from, $to)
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
     * Pending credit-card expenses of one account expected in the period, grouped by expected date.
     *
     * @param  array{category_id?: int, search?: string, purchase_from?: string, purchase_to?: string}  $filters
     * @return list<array{expected_date: string, count: int, total: string, expense_ids: list<int>}>
     */
    public function bulkPaymentGroups(int|string $userId, int $accountId, string $from, string $to, array $filters): array
    {
        $groups = [];
        foreach ($this->entries->pendingCardExpenses($userId, $accountId, $from, $to, $filters, false) as $entry) {
            $date = $entry->expected_date;
            $group = $groups[$date] ?? ['expected_date' => $date, 'count' => 0, 'total' => BigDecimal::zero(), 'expense_ids' => []];
            $group['count']++;
            $group['total'] = $group['total']->plus($entry->amount);
            $group['expense_ids'][] = $entry->getKey();
            $groups[$date] = $group;
        }

        return array_values(array_map(fn (array $group): array => [...$group, 'total' => (string) $group['total']->toScale(2)], $groups));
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

    /**
     * Completed income and expense sums per calendar month of their actual date, in one grouped read.
     *
     * @return array<string, array{income: string, expense: string}> keyed by Y-m
     */
    public function completedByMonth(int|string $userId, string $from, string $to): array
    {
        $rows = Entry::forOwner($userId)->toBase()
            ->whereNotNull('actual_date')->whereBetween('actual_date', [$from, $to])
            ->selectRaw("to_char(actual_date, 'YYYY-MM') AS month, type, SUM(amount) AS total")
            ->groupBy('month', 'type')->get();

        $months = [];
        foreach ($rows as $row) {
            $months[$row->month][$row->type] = (string) BigDecimal::of((string) $row->total)->toScale(2);
        }

        return $months;
    }

    /**
     * Completed expense totals per category of the inclusive period, largest first.
     *
     * @return list<array{category_id: int, name: string, total: string}>
     */
    public function completedExpensesByCategory(int|string $userId, string $from, string $to): array
    {
        return Entry::query()->where('entries.user_id', $userId)->toBase()
            ->join('categories', 'categories.id', '=', 'entries.category_id')
            ->where('entries.type', 'expense')->whereNotNull('entries.actual_date')->whereBetween('entries.actual_date', [$from, $to])
            ->selectRaw('categories.id AS category_id, categories.name AS name, SUM(entries.amount) AS total')
            ->groupBy('categories.id', 'categories.name')
            ->orderByRaw('SUM(entries.amount) DESC')->orderBy('categories.name')->orderBy('categories.id')->get()
            ->map(fn ($row): array => ['category_id' => (int) $row->category_id, 'name' => $row->name, 'total' => (string) BigDecimal::of((string) $row->total)->toScale(2)])
            ->all();
    }

    public function categoryVisibleTo(int|string $userId, int $categoryId): bool
    {
        return Category::visibleTo($userId)->whereKey($categoryId)->exists();
    }
}
