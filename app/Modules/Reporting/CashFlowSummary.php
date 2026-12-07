<?php

namespace App\Modules\Reporting;

use App\Modules\Accounts\PublicApi\AccountReports;
use App\Modules\Entries\PublicApi\EntryMovements;
use App\Modules\Entries\PublicApi\RecurrenceForecast;
use Brick\Math\BigDecimal;
use Illuminate\Http\Exceptions\HttpResponseException;

/** Monthly balances and projection shared by Cash Flow and the Dashboard. */
final class CashFlowSummary
{
    public function __construct(
        private readonly EntryMovements $entries,
        private readonly AccountReports $accounts,
        private readonly RecurrenceForecast $forecast,
    ) {}

    /**
     * Refuses to answer while recurring occurrences through the period end are not prepared, so a projection
     * is never shown as definitive when it is missing scheduled movements.
     *
     * @return array<string, string>
     */
    public function forPeriod(int|string $userId, string $from, string $to, string $today, ?int $account = null): array
    {
        if ($this->forecast->hasUnprepared($userId, $to, $account)) {
            throw new HttpResponseException(response()->json([
                'message' => 'Prepare the period before requesting its projection.',
                'code' => 'projection_not_prepared',
            ], 422));
        }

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

        return [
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
        ];
    }
}
