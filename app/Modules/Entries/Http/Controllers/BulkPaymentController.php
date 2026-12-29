<?php

namespace App\Modules\Entries\Http\Controllers;

use App\Modules\Entries\Http\Requests\BulkPaymentRequest;
use App\Modules\Entries\PublicApi\Entries;
use App\Modules\Entries\PublicApi\EntryAccounts;
use App\Support\BusinessDate;
use App\Support\Submissions;
use Brick\Math\BigDecimal;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Settles the confirmed pending credit-card expenses of one account and expected date in a single transaction. */
final class BulkPaymentController
{
    public function __construct(private readonly EntryAccounts $accounts, private readonly Entries $entries) {}

    public function __invoke(BulkPaymentRequest $request): JsonResponse
    {
        $userId = $request->user()->getAuthIdentifier();
        $fields = $request->safe()->only(['account_id', 'expected_date', 'actual_date', 'count', 'total']);
        $ids = array_map('intval', $request->validated('expense_ids'));
        sort($ids);
        $fields = ['account_id' => (int) $fields['account_id'], 'actual_date' => $fields['actual_date'], 'count' => (int) $fields['count'],
            'expected_date' => $fields['expected_date'], 'expense_ids' => $ids, 'total' => $fields['total']];
        $submission = $request->validated('submission_id');
        // The filters narrow the set the user confirmed, so they must match the preview exactly.
        $filters = array_filter([
            'category_id' => $request->validated('category_id') === null ? null : (int) $request->validated('category_id'),
            'search' => trim((string) $request->validated('search')),
            'purchase_from' => $request->validated('purchase_from'),
            'purchase_to' => $request->validated('purchase_to'),
        ], fn (mixed $value): bool => $value !== null && $value !== '');
        $start = BusinessDate::month($request->validated('month'));

        $result = DB::transaction(function () use ($userId, $fields, $ids, $submission, $filters, $start, $request): array {
            $previous = Submissions::claim($userId, $submission, 'bulk-payment', $fields, fn () => $this->result($userId, $fields, $ids));
            if ($previous !== null) {
                return $previous;
            }

            // Lock the expenses, then the account, as the single expense workflow does.
            $eligible = $this->entries->pendingCardExpenses($userId, $fields['account_id'], $start->toDateString(), $start->endOfMonth()->toDateString(), $filters, true)
                ->where('expected_date', $fields['expected_date']);
            $total = $eligible->reduce(fn (BigDecimal $sum, $entry) => $sum->plus($entry->amount), BigDecimal::zero());
            if ($eligible->pluck('id')->map(intval(...))->sort()->values()->all() !== $ids
                || $eligible->count() !== $fields['count'] || (string) $total->toScale(2) !== $fields['total']) {
                throw ValidationException::withMessages(['expense_ids' => 'The pending expenses changed. Review them and confirm again.']);
            }

            $this->accounts->lockActive($userId, [$fields['account_id']]);
            $changes = [];
            foreach ($eligible as $entry) {
                $row = ['account_id' => $entry->account_id, 'amount' => $entry->amount];
                foreach ($this->entries->balanceChanges('expense', [...$row, 'actual_date' => null], [...$row, 'actual_date' => $fields['actual_date']]) as $accountId => $change) {
                    $changes[$accountId] = ($changes[$accountId] ?? BigDecimal::zero())->plus($change);
                }
            }
            $this->accounts->confirmBalanceChanges($userId, $changes, $request->validated('confirmed_balances', []));

            $this->entries->settle($userId, $ids, $fields['actual_date']);
            Submissions::complete($userId, $submission, $ids[0]);

            return $this->result($userId, $fields, $ids);
        }, 3);

        return response()->json(['data' => $result], 200, ['Cache-Control' => 'private, no-store']);
    }

    /** @return array<string, mixed>|null */
    private function result(int|string $userId, array $fields, array $ids): ?array
    {
        $items = $this->entries->expensesByIds($userId, $ids);

        return $items === [] ? null : [
            'account_id' => $fields['account_id'], 'expected_date' => $fields['expected_date'], 'actual_date' => $fields['actual_date'],
            'count' => $fields['count'], 'total' => $fields['total'], 'items' => $items,
        ];
    }
}
