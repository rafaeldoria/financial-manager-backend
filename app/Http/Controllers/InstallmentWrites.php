<?php

namespace App\Http\Controllers;

use App\Modules\Accounts\PublicApi\MovementAccounts;
use App\Modules\Entries\Http\Controllers\InstallmentController;
use App\Modules\Entries\Http\Requests\InstallmentRequest;
use Illuminate\Http\JsonResponse;

final class InstallmentWrites
{
    public function __construct(
        private readonly MovementAccounts $accounts,
        private readonly InstallmentController $installments,
    ) {}

    public function store(InstallmentRequest $request): JsonResponse
    {
        return $this->installments->store($request, $this->accounts->lockActive(...));
    }

    public function update(InstallmentRequest $request, string $plan): JsonResponse
    {
        return $this->installments->update($request, $plan, $this->accounts->lockActive(...));
    }
}
