<?php

namespace App\Http\Controllers;

use App\Modules\Accounts\PublicApi\MovementAccounts;
use App\Modules\Entries\Http\Controllers\RecurrenceController;
use App\Modules\Entries\Http\Requests\RecurrenceRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class RecurrenceWrites
{
    public function __construct(
        private readonly MovementAccounts $accounts,
        private readonly RecurrenceController $recurrences,
    ) {}

    public function store(RecurrenceRequest $request): JsonResponse
    {
        return $this->recurrences->store($request, $this->accounts->lockActive(...));
    }

    public function occurrences(Request $request, string $series): JsonResponse
    {
        return $this->recurrences->occurrences($request, $series, $this->accounts->lockActive(...));
    }

    public function update(RecurrenceRequest $request, string $series): JsonResponse
    {
        return $this->recurrences->update($request, $series, $this->accounts->lockActive(...));
    }
}
