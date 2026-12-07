<?php

namespace App\Modules\Entries\PublicApi;

use App\Modules\Entries\Models\Category;
use App\Modules\Entries\Models\Entry;
use App\Support\BusinessDate;
use Brick\Math\BigDecimal;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class Entries
{
    public function page(int|string $userId, string $type): array
    {
        $items = $this->owned($userId, $type)->orderByDesc('id')->simplePaginate(20);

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
        $entry->fill($fields)->save();

        return $this->entryData($entry);
    }

    public function delete(int|string $userId, string $type, string $id): void
    {
        $this->owned($userId, $type)->whereKey($id)->delete();
    }

    public function claimExpenseSubmission(int|string $userId, string $key, array $fields): ?array
    {
        $fingerprint = hash('sha256', json_encode($fields, JSON_THROW_ON_ERROR));

        // The unique key serializes retries before they can create another entry.
        DB::table('expense_submissions')->upsert([
            'user_id' => $userId,
            'submission_id' => $key,
            'fingerprint' => $fingerprint,
        ], ['user_id', 'submission_id'], ['submission_id']);
        $submission = DB::table('expense_submissions')
            ->where(['user_id' => $userId, 'submission_id' => $key])
            ->lockForUpdate()->first();
        if ($submission->fingerprint !== $fingerprint) {
            throw ValidationException::withMessages(['submission_id' => 'This submission was already used for different details. Check your expense history before creating a new expense.']);
        }

        if ($submission->entry_id === null && $submission->completed) {
            throw ValidationException::withMessages(['submission_id' => 'The expense from this submission was deleted.']);
        }

        return $submission->entry_id === null ? null : $this->find($userId, 'expense', (string) $submission->entry_id);
    }

    public function completeExpenseSubmission(int|string $userId, string $key, int $entryId): void
    {
        DB::table('expense_submissions')->where(['user_id' => $userId, 'submission_id' => $key])->update(['entry_id' => $entryId, 'completed' => true]);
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
            'status' => $pending ? 'pending' : ($entry->type === 'income' ? 'received' : 'paid'),
            'due' => $pending ? match ($entry->expected_date <=> $today) {
                -1 => 'overdue',
                0 => 'today',
                1 => 'future',
            } : null,
        ];
    }
}
