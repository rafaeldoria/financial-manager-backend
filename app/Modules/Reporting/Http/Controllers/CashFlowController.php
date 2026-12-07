<?php

namespace App\Modules\Reporting\Http\Controllers;

use App\Modules\Accounts\PublicApi\AccountReports;
use App\Modules\Entries\PublicApi\EntryMovements;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class CashFlowController
{
    private const PER_PAGE = 20;

    public function __construct(private readonly EntryMovements $entries, private readonly AccountReports $accounts) {}

    public function movements(Request $request): JsonResponse
    {
        $userId = $request->user()->getAuthIdentifier();
        [$month, $from, $to] = $this->period($request);
        $page = (int) ($request->validate(['page' => ['sometimes', 'integer', 'min:1', 'max:100000']])['page'] ?? 1);

        $labels = $this->accounts->labels($userId);
        $rows = [...$this->entries->inPeriod($userId, $from, $to), ...$this->accounts->transfersInPeriod($userId, $from, $to)];
        usort($rows, fn (array $a, array $b): int => [$a['date'], $a['kind'], $a['id']] <=> [$b['date'], $b['kind'], $b['id']]);

        $items = array_map(fn (array $row): array => $this->movement($row, $labels), array_slice($rows, ($page - 1) * self::PER_PAGE, self::PER_PAGE));

        return response()->json(['data' => [
            'month' => $month,
            'items' => $items,
            'page' => $page,
            'has_more' => count($rows) > $page * self::PER_PAGE,
        ]]);
    }

    public function summary(Request $request): JsonResponse
    {
        $userId = $request->user()->getAuthIdentifier();
        [$month, $from, $to] = $this->period($request);
        $today = $this->today();

        $totals = $this->entries->totals($userId, $from, $to, $today);
        $balances = $this->accounts->openingBalances($userId, $from, $to);
        $opening = BigDecimal::of($balances['opening'])->plus(BigDecimal::of($totals['before_income'])->minus($totals['before_expense']));
        $projected = $opening->plus($balances['created_in_period'])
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
            'current_balance' => $this->accounts->currentBalance($userId, $today),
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

    /** @param array<int, array{name: string, archived: bool}> $labels */
    private function movement(array $row, array $labels): array
    {
        if ($row['kind'] === 'transfer') {
            return [...$row, 'status' => 'completed', 'due' => null, 'description' => null,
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
