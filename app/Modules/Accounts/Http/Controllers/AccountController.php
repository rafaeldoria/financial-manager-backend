<?php

namespace App\Modules\Accounts\Http\Controllers;

use App\Modules\Accounts\Http\Requests\StoreAccountRequest;
use App\Modules\Accounts\Models\Account;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use RuntimeException;

final class AccountController
{
    public function index(Request $request): JsonResponse
    {
        try {
            $accounts = Account::query()
                ->where('user_id', $request->user()->getAuthIdentifier())
                ->orderByDesc('id')
                ->get(['id', 'name', 'opening_balance']);
        } catch (QueryException) {
            throw new RuntimeException('Unable to list financial accounts.');
        }

        return response()->json(['data' => $accounts->map($this->accountData(...))], headers: [
            'Cache-Control' => 'private, no-store',
        ]);
    }

    public function store(StoreAccountRequest $request): JsonResponse
    {
        $account = new Account($request->safe()->only(['name', 'opening_balance']));
        $account->user_id = $request->user()->getAuthIdentifier();

        try {
            $account->save();
        } catch (QueryException) {
            // The insert bindings contain the account name and opening balance.
            throw new RuntimeException('Unable to create the financial account.');
        }

        return response()->json(['data' => $this->accountData($account)], Response::HTTP_CREATED);
    }

    private function accountData(Account $account): array
    {
        return [
            'id' => $account->getKey(),
            'name' => $account->name,
            'current_balance' => $account->currentBalance(),
        ];
    }
}
