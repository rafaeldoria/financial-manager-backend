<?php

namespace App\Http\Controllers;

use App\Modules\Accounts\PublicApi\MovementAccounts;
use App\Modules\Entries\PublicApi\RecurrenceForecast;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class CashFlowPreparation
{
    public function __construct(private readonly MovementAccounts $accounts, private readonly RecurrenceForecast $forecast) {}

    public function __invoke(Request $request): JsonResponse
    {
        $month = $request->validate(['month' => ['required', 'date_format:Y-m', 'before_or_equal:'.now(config('app.timezone'))->addYears(5)->format('Y-m')]])['month'];
        $end = CarbonImmutable::createFromFormat('!Y-m', $month, config('app.timezone'))->endOfMonth()->toDateString();
        $this->forecast->prepare($request->user()->getAuthIdentifier(), $end, $this->accounts->lockActive(...));

        return response()->json(['data' => ['month' => $month, 'prepared_through' => $end]]);
    }
}
