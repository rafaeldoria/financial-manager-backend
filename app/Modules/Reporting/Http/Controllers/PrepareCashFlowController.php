<?php

namespace App\Modules\Reporting\Http\Controllers;

use App\Modules\Entries\PublicApi\RecurrenceForecast;
use App\Support\BusinessDate;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class PrepareCashFlowController
{
    public function __construct(private readonly RecurrenceForecast $forecast) {}

    public function __invoke(Request $request): JsonResponse
    {
        $month = $request->validate(['month' => ['required', 'date_format:Y-m', 'before_or_equal:'.BusinessDate::now()->addYears(5)->format('Y-m')]])['month'];
        $end = BusinessDate::month($month)->endOfMonth()->toDateString();
        $complete = $this->forecast->prepare($request->user()->getAuthIdentifier(), $end);

        return response()->json(['data' => ['month' => $month, 'prepared_through' => $end, 'complete' => $complete]]);
    }
}
