<?php

namespace App\Modules\Reporting\Http\Controllers;

use App\Modules\Entries\PublicApi\EntryMovements;
use App\Modules\Reporting\CashFlowSummary;
use App\Support\BusinessDate;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class DashboardController
{
    private const MONTHS = 6;

    public function __construct(private readonly EntryMovements $entries, private readonly CashFlowSummary $summary) {}

    public function summary(Request $request): JsonResponse
    {
        $now = $this->now();
        $from = $now->startOfMonth()->toDateString();
        $figures = $this->summary->forPeriod($request->user()->getAuthIdentifier(), $from, $now->endOfMonth()->toDateString(), $now->toDateString());

        return response()->json(['data' => [
            'month' => $now->format('Y-m'),
            'current_balance' => $figures['current_balance'],
            'projected_balance' => $figures['projected_balance'],
            'income' => $figures['completed_income'],
            'expense' => $figures['completed_expense'],
            'result' => (string) BigDecimal::of($figures['completed_income'])->minus($figures['completed_expense'])->toScale(2),
        ]]);
    }

    public function comparison(Request $request): JsonResponse
    {
        $last = $this->now()->startOfMonth();
        $first = $last->subMonthsNoOverflow(self::MONTHS - 1);
        $totals = $this->entries->completedByMonth($request->user()->getAuthIdentifier(), $first->toDateString(), $last->endOfMonth()->toDateString());

        $months = [];
        for ($month = $first; $month <= $last; $month = $month->addMonthNoOverflow()) {
            $income = BigDecimal::of($totals[$month->format('Y-m')]['income'] ?? '0');
            $expense = BigDecimal::of($totals[$month->format('Y-m')]['expense'] ?? '0');
            $months[] = [
                'month' => $month->format('Y-m'),
                'income' => (string) $income->toScale(2),
                'expense' => (string) $expense->toScale(2),
                'result' => (string) $income->minus($expense)->toScale(2),
            ];
        }

        return response()->json(['data' => ['from' => $first->format('Y-m'), 'to' => $last->format('Y-m'), 'months' => $months]]);
    }

    public function categories(Request $request): JsonResponse
    {
        $now = $this->now();
        $rows = $this->entries->completedExpensesByCategory($request->user()->getAuthIdentifier(), $now->startOfMonth()->toDateString(), $now->endOfMonth()->toDateString());
        $total = array_reduce($rows, fn (BigDecimal $sum, array $row): BigDecimal => $sum->plus($row['total']), BigDecimal::zero());

        $categories = array_map(fn (array $row): array => [
            ...$row,
            'share' => (string) BigDecimal::of($row['total'])->multipliedBy(100)->dividedBy($total, 2, RoundingMode::HalfUp),
        ], $total->isPositive() ? $rows : []);

        return response()->json(['data' => ['month' => $now->format('Y-m'), 'total' => (string) $total->toScale(2), 'categories' => $categories]]);
    }

    private function now(): CarbonImmutable
    {
        return BusinessDate::now();
    }
}
