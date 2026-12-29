<?php

namespace App\Modules\Entries\PublicApi;

use App\Modules\Entries\Models\Category;
use App\Modules\Entries\Models\Entry;
use App\Support\BusinessDate;
use Brick\Math\BigDecimal;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Validation\ValidationException;

final class Entries
{
    public const PER_PAGE = 20;

    /**
     * One page of the user's entries, newest ID first. The filters combine with AND and the date ranges are inclusive.
     * A purchase date bound leaves out entries without a purchase date.
     *
     * @param  array{search?: string, account_id?: int|string, category_id?: int|string, status?: string, purchase_from?: string, purchase_to?: string, expected_from?: string, expected_to?: string}  $filters
     */
    public function page(int|string $userId, string $type, array $filters = [], int $perPage = self::PER_PAGE): array
    {
        $query = $this->owned($userId, $type);

        foreach (['account_id', 'category_id'] as $column) {
            if (isset($filters[$column])) {
                $query->where($column, (int) $filters[$column]);
            }
        }
        if (isset($filters['status'])) {
            $filters['status'] === 'pending' ? $query->whereNull('actual_date') : $query->whereNotNull('actual_date');
        }
        foreach (['purchase' => 'purchase_date', 'expected' => 'expected_date'] as $range => $column) {
            if (isset($filters[$range.'_from'])) {
                $query->where($column, '>=', $filters[$range.'_from']);
            }
            if (isset($filters[$range.'_to'])) {
                $query->where($column, '<=', $filters[$range.'_to']);
            }
        }
        if (isset($filters['search'])) {
            $query->descriptionContains($filters['search']);
        }

        $items = $query->orderByDesc('id')->simplePaginate($perPage);

        return [
            'items' => $items->getCollection()->map($this->entryData(...))->all(),
            'page' => $items->currentPage(),
            'has_more' => $items->hasMorePages(),
        ];
    }

    public function find(int|string $userId, string $type, string $id): array
    {
        return $this->entryData($this->owned($userId, $type)->findOrFail($id));
    }

    public function findOrNull(int|string $userId, string $type, int $id): ?array
    {
        $entry = $this->owned($userId, $type)->find($id);

        return $entry === null ? null : $this->entryData($entry);
    }

    public function lock(int|string $userId, string $type, string $id): array
    {
        return $this->entryData($this->owned($userId, $type)->lockForUpdate()->findOrFail($id));
    }

    /** @return Builder<Entry> */
    private function owned(int|string $userId, string $type): Builder
    {
        return Entry::forOwner($userId)->where('type', $type);
    }

    public function lockCategory(int|string $userId, string $type, int $categoryId): void
    {
        $category = Category::visibleTo($userId)->where('type', $type)->lockForUpdate()->find($categoryId);

        if ($category === null) {
            throw ValidationException::withMessages(['category_id' => "Choose an available {$type} category."]);
        }
    }

    public function save(int|string $userId, string $type, array $fields, ?string $id): array
    {
        $entry = $id === null ? new Entry : $this->owned($userId, $type)->lockForUpdate()->findOrFail($id);
        $entry->user_id = $userId;
        $entry->type = $type;
        $entry->fill($fields);
        // A credit card expense has no other method, whichever request shape or schedule set the flag.
        if ($entry->is_credit_card) {
            $entry->payment_method = null;
        }
        $entry->save();

        return $this->entryData($entry);
    }

    /**
     * The pending credit-card expenses of one account that are expected inside the inclusive period.
     *
     * @param  array{category_id?: int, search?: string, purchase_from?: string, purchase_to?: string}  $filters
     * @return Collection<int, Entry>
     */
    public function pendingCardExpenses(int|string $userId, int $accountId, string $from, string $to, array $filters, bool $lock): Collection
    {
        $query = $this->owned($userId, 'expense')->where('is_credit_card', true)->whereNull('actual_date')
            ->where('account_id', $accountId)->whereBetween('expected_date', [$from, $to])
            ->purchasedWithin($filters)
            ->orderBy('expected_date')->orderBy('id');
        if (isset($filters['category_id'])) {
            $query->where('category_id', $filters['category_id']);
        }
        if (isset($filters['search'])) {
            $query->descriptionContains($filters['search']);
        }

        return ($lock ? $query->lockForUpdate() : $query)->get();
    }

    /** Marks the user's pending expenses as paid on the date. Lock them and check their state first. */
    public function settle(int|string $userId, array $ids, string $actualDate): void
    {
        $this->owned($userId, 'expense')->whereKey($ids)->whereNull('actual_date')->update(['actual_date' => $actualDate]);
    }

    /** @return list<array<string, mixed>> The user's expenses with these ids, or an empty list unless every one exists. */
    public function expensesByIds(int|string $userId, array $ids): array
    {
        $items = $this->owned($userId, 'expense')->whereKey($ids)->orderBy('id')->get();

        return $items->count() === count($ids) ? $items->map($this->entryData(...))->all() : [];
    }

    public function delete(int|string $userId, string $type, string $id): void
    {
        $this->owned($userId, $type)->whereKey($id)->delete();
    }

    /**
     * How each account's current balance changes when an entry goes from $original to $replacement.
     * Only settled entries count; either side may be null (creation, deletion) or pending.
     *
     * @param  array{account_id: int, amount: string, actual_date: string|null}|null  $original
     * @param  array{account_id: int, amount: string, actual_date: string|null}|null  $replacement
     * @return array<int, BigDecimal>
     */
    public function balanceChanges(string $type, ?array $original, ?array $replacement): array
    {
        $today = BusinessDate::today();
        $changes = [];
        foreach ([[$original, true], [$replacement, false]] as [$entry, $removed]) {
            if ($entry === null || $entry['actual_date'] === null || $entry['actual_date'] > $today) {
                continue;
            }

            $effect = BigDecimal::of($entry['amount']);
            $effect = ($type === 'expense') === $removed ? $effect : $effect->negated();
            $changes[$entry['account_id']] = ($changes[$entry['account_id']] ?? BigDecimal::zero())->plus($effect);
        }

        return $changes;
    }

    public function entryData(Entry $entry): array
    {
        $today = BusinessDate::today();
        $pending = $entry->actual_date === null;

        return [
            'id' => $entry->getKey(),
            'account_id' => $entry->account_id,
            'category_id' => $entry->category_id,
            'amount' => $entry->amount,
            'description' => $entry->description,
            'expected_date' => $entry->expected_date,
            'actual_date' => $entry->actual_date,
            'is_credit_card' => (bool) $entry->is_credit_card,
            'payment_method' => $entry->is_credit_card ? 'credit_card' : $entry->payment_method,
            'purchase_date' => $entry->purchase_date,
            'status' => $pending ? 'pending' : ($entry->type === 'income' ? 'received' : 'paid'),
            'due' => $pending ? match ($entry->expected_date <=> $today) {
                -1 => 'overdue',
                0 => 'today',
                1 => 'future',
            } : null,
        ];
    }
}
