<?php

namespace App\Modules\Reporting\Http\Controllers;

use App\Modules\Accounts\PublicApi\AccountReports;
use App\Modules\Entries\PublicApi\EntryMovements;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

final class CashFlowController
{
    private const PER_PAGE = 20;

    public function __construct(private readonly EntryMovements $entries, private readonly AccountReports $accounts) {}

    public function movements(Request $request): JsonResponse
    {
        $userId = $request->user()->getAuthIdentifier();
        [$month, $from, $to] = $this->period($request);
        $page = (int) ($request->validate(['page' => ['sometimes', 'integer', 'min:1', 'max:100000']])['page'] ?? 1);

        $filters = $this->filters($request, $userId);
        $account = $filters['account_id'] ?? null;
        $labels = $this->accounts->labels($userId);
        $type = $filters['type'] ?? null;
        $entryFilters = [...$filters, 'type' => in_array($type, ['income', 'expense'], true) ? $type : null];
        $rows = $type === 'transfer' ? [] : $this->entries->inPeriod($userId, $from, $to, array_filter($entryFilters, fn ($value) => $value !== null));
        if (($type === null || $type === 'transfer') && ! isset($filters['category_id']) && ! isset($filters['search'])) {
            $rows = [...$rows, ...$this->accounts->transfersInPeriod($userId, $from, $to, $account)];
        }
        usort($rows, fn (array $a, array $b): int => [$a['date'], $a['kind'], $a['id']] <=> [$b['date'], $b['kind'], $b['id']]);

        $subtotals = ['income' => BigDecimal::zero(), 'expense' => BigDecimal::zero()];
        foreach ($rows as $row) {
            if ($row['kind'] !== 'transfer') {
                $subtotals[$row['kind']] = $subtotals[$row['kind']]->plus($row['amount']);
            }
        }

        $items = array_map(fn (array $row): array => $this->movement($row, $labels, $account), array_slice($rows, ($page - 1) * self::PER_PAGE, self::PER_PAGE));

        return response()->json(['data' => [
            'month' => $month,
            'items' => $items,
            'page' => $page,
            'has_more' => count($rows) > $page * self::PER_PAGE,
            'subtotals' => ['income' => (string) $subtotals['income']->toScale(2), 'expense' => (string) $subtotals['expense']->toScale(2)],
        ]]);
    }

    public function summary(Request $request): JsonResponse
    {
        $userId = $request->user()->getAuthIdentifier();
        [$month, $from, $to] = $this->period($request);
        $today = $this->today();
        $account = $this->filters($request, $userId)['account_id'] ?? null;

        $totals = $this->entries->totals($userId, $from, $to, $today, $account);
        $balances = $this->accounts->openingBalances($userId, $from, $to, $account);
        $opening = BigDecimal::of($balances['opening'])->plus(BigDecimal::of($totals['before_income'])->minus($totals['before_expense']));
        $transfers = BigDecimal::zero();
        if ($account !== null) {
            $opening = $opening->plus($this->accounts->transferNet($userId, $account, $from));
            $transfers = BigDecimal::of($this->accounts->transferNet($userId, $account, $from, $to));
        }
        $projected = $opening->plus($transfers)->plus($balances['created_in_period'])
            ->plus($totals['completed_income'])->minus($totals['completed_expense'])
            ->plus($totals['open_income'])->minus($totals['open_expense']);

        return response()->json(['data' => [
            'month' => $month,
            'opening_balance' => (string) $opening->toScale(2),
            'accounts_created_opening_balance' => $balances['created_in_period'],
            'completed_income' => $totals['completed_income'],
            'completed_expense' => $totals['completed_expense'],
            'pending_income' => $totals['pending_income'],
            'pending_expense' => $totals['pending_expense'],
            'overdue_income' => $totals['overdue_income'],
            'overdue_expense' => $totals['overdue_expense'],
            'current_balance' => $this->accounts->currentBalance($userId, $today, $account),
            'projected_balance' => (string) $projected->toScale(2),
        ]]);
    }

    /** @return array{string, string, string} */
    private function period(Request $request): array
    {
        $month = $request->validate(['month' => ['sometimes', 'date_format:Y-m']])['month']
            ?? CarbonImmutable::now(config('app.timezone'))->format('Y-m');
        $start = CarbonImmutable::createFromFormat('!Y-m', $month, config('app.timezone'));

        return [$month, $start->toDateString(), $start->endOfMonth()->toDateString()];
    }

    /** @return array{account_id?: int, category_id?: int, type?: string, search?: string} */
    private function filters(Request $request, int|string $userId): array
    {
        $fields = $request->validate([
            'account_id' => ['sometimes', 'integer', 'min:1'],
            'category_id' => ['sometimes', 'integer', 'min:1'],
            'type' => ['sometimes', 'in:all,income,expense,transfer'],
            'search' => ['sometimes', 'nullable', 'string', 'max:100'],
        ]);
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

    private function today(): string
    {
        return now(config('app.timezone'))->toDateString();
    }
}
