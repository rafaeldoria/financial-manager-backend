<?php

namespace App\Modules\Reporting\Http\Controllers;

use App\Modules\Accounts\PublicApi\AccountReports;
use App\Modules\Entries\PublicApi\EntryMovements;
use App\Modules\Reporting\CashFlowSummary;
use App\Support\BusinessDate;
use App\Support\DateRange;
use App\Support\PageSize;
use Brick\Math\BigDecimal;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

final class CashFlowController
{
    private const PER_PAGE = 20;

    public function __construct(private readonly EntryMovements $entries, private readonly AccountReports $accounts, private readonly CashFlowSummary $summary) {}

    public function movements(Request $request): JsonResponse
    {
        $userId = $request->user()->getAuthIdentifier();
        [$month, $from, $to] = $this->period($request);
        $paging = $request->validate(['page' => ['sometimes', 'integer', 'min:1', 'max:100000'], 'per_page' => PageSize::RULE]);
        $page = (int) ($paging['page'] ?? 1);
        $perPage = (int) ($paging['per_page'] ?? self::PER_PAGE);

        $filters = $this->filters($request, $userId);
        $purchased = $this->purchaseRange($request);
        $account = $filters['account_id'] ?? null;
        $labels = $this->accounts->labels($userId);
        $type = $filters['type'] ?? null;
        $entryFilters = [...$filters, ...$purchased, 'type' => in_array($type, ['income', 'expense'], true) ? $type : null];
        $cardOnly = isset($filters['credit_card']);
        $rows = $type === 'transfer' || ($cardOnly && $type === 'income') ? [] : $this->entries->inPeriod($userId, $from, $to, array_filter($entryFilters, fn ($value) => $value !== null));
        if (! $cardOnly && $purchased === [] && ($type === null || $type === 'transfer') && ! isset($filters['category_id']) && ! isset($filters['search'])) {
            $rows = [...$rows, ...$this->accounts->transfersInPeriod($userId, $from, $to, $account)];
        }
        usort($rows, fn (array $a, array $b): int => [$a['date'], $a['kind'], $a['id']] <=> [$b['date'], $b['kind'], $b['id']]);

        $subtotals = ['income' => BigDecimal::zero(), 'expense' => BigDecimal::zero()];
        foreach ($rows as $row) {
            if ($row['kind'] !== 'transfer') {
                $subtotals[$row['kind']] = $subtotals[$row['kind']]->plus($row['amount']);
            }
        }

        $items = array_map(fn (array $row): array => $this->movement($row, $labels, $account), array_slice($rows, ($page - 1) * $perPage, $perPage));

        return response()->json(['data' => [
            'month' => $month,
            'items' => $items,
            'page' => $page,
            'has_more' => count($rows) > $page * $perPage,
            'subtotals' => ['income' => (string) $subtotals['income']->toScale(2), 'expense' => (string) $subtotals['expense']->toScale(2)],
        ]]);
    }

    public function summary(Request $request): JsonResponse
    {
        $userId = $request->user()->getAuthIdentifier();
        [$month, $from, $to] = $this->period($request);
        $today = BusinessDate::today();
        $account = $this->filters($request, $userId)['account_id'] ?? null;

        return response()->json(['data' => ['month' => $month, ...$this->summary->forPeriod($userId, $from, $to, $today, $account)]]);
    }

    public function bulkPayment(Request $request): JsonResponse
    {
        $userId = $request->user()->getAuthIdentifier();
        [, $from, $to] = $this->period($request);
        $filters = $this->filters($request, $userId);
        $purchased = $this->purchaseRange($request);
        if (! isset($filters['account_id'])) {
            throw ValidationException::withMessages(['account_id' => 'Choose an account.']);
        }

        return response()->json(['data' => [
            'today' => BusinessDate::today(),
            'groups' => $this->entries->bulkPaymentGroups($userId, $filters['account_id'], $from, $to, [...array_intersect_key($filters, ['category_id' => 1, 'search' => 1]), ...$purchased]),
        ]], 200, ['Cache-Control' => 'private, no-store']);
    }

    /** @return array{string, string, string} */
    private function period(Request $request): array
    {
        $month = $request->validate(['month' => ['sometimes', 'date_format:Y-m']])['month']
            ?? BusinessDate::now()->format('Y-m');
        $start = BusinessDate::month($month);

        return [$month, $start->toDateString(), $start->endOfMonth()->toDateString()];
    }

    /**
     * The purchase date bounds in use. Only the list and bulk payment take them, so balances never change.
     *
     * @return array{purchase_from?: string, purchase_to?: string}
     */
    private function purchaseRange(Request $request): array
    {
        $fields = $request->validate(DateRange::rules($request, 'purchase'), [], DateRange::attributes('purchase', 'purchase date'));

        return array_filter($fields, fn (?string $value): bool => $value !== null && $value !== '');
    }

    /** @return array{account_id?: int, category_id?: int, type?: string, search?: string, credit_card?: bool} */
    private function filters(Request $request, int|string $userId): array
    {
        $fields = $request->validate([
            'account_id' => ['sometimes', 'integer', 'min:1'],
            'category_id' => ['sometimes', 'integer', 'min:1'],
            'type' => ['sometimes', 'in:all,income,expense,transfer'],
            'search' => ['sometimes', 'nullable', 'string', 'max:100'],
            'credit_card' => ['sometimes', 'boolean'],
        ]);
        if (! $request->boolean('credit_card')) {
            unset($fields['credit_card']);
        } else {
            $fields['credit_card'] = true;
        }
        if (isset($fields['account_id']) && ! $this->accounts->owns($userId, $fields['account_id'])) {
            throw ValidationException::withMessages(['account_id' => 'Choose one of your accounts.']);
        }
        if (isset($fields['category_id']) && ! $this->entries->categoryVisibleTo($userId, $fields['category_id'])) {
            throw ValidationException::withMessages(['category_id' => 'Choose one of your categories.']);
        }
        if (($fields['type'] ?? 'all') === 'all') {
            unset($fields['type']);
        }
        if (trim($fields['search'] ?? '') === '') {
            unset($fields['search']);
        } else {
            $fields['search'] = trim($fields['search']);
        }

        return $fields;
    }

    /** @param array<int, array{name: string, archived: bool}> $labels */
    private function movement(array $row, array $labels, ?int $account): array
    {
        if ($row['kind'] === 'transfer') {
            $direction = $account === null ? null : ($row['destination_account_id'] === $account ? 'in' : 'out');

            return [...$row, 'direction' => $direction, 'status' => 'completed', 'due' => null, 'description' => null,
                'source_account' => $labels[$row['source_account_id']] ?? null,
                'destination_account' => $labels[$row['destination_account_id']] ?? null];
        }

        return [...$row, 'account' => $labels[$row['account_id']] ?? null];
    }
}
