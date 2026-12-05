<?php

namespace App\Modules\Accounts\Http\Controllers;

use App\Modules\Accounts\Http\Requests\SaveAccountRequest;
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
            $accounts = Account::forOwner($request->user()->getAuthIdentifier())
                ->orderByDesc('id')
                ->get(['id', 'name', 'opening_balance']);
        } catch (QueryException) {
            throw new RuntimeException('Unable to list financial accounts.');
        }

        return response()->json(['data' => $accounts->map($this->accountData(...))], headers: [
            'Cache-Control' => 'private, no-store',
        ]);
    }

    public function store(SaveAccountRequest $request): JsonResponse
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

    public function show(Request $request, string $account): JsonResponse
    {
        $ownedAccount = Account::forOwner($request->user()->getAuthIdentifier())->findOrFail($account);

        return $this->accountDetails($ownedAccount);
    }

    public function update(SaveAccountRequest $request): JsonResponse
    {
        $account = $request->account();
        $account->fill($request->safe()->only(['name', 'opening_balance']));

        try {
            $account->save();
            $account->refresh();
        } catch (QueryException) {
            // The update bindings can contain the account name and opening balance.
            throw new RuntimeException('Unable to update the financial account.');
        }

        return $this->accountDetails($account);
    }

    public function destroy(Request $request, string $account): Response
    {
        try {
            $deleted = Account::forOwner($request->user()->getAuthIdentifier())->whereKey($account)->delete();
        } catch (QueryException) {
            throw new RuntimeException('Unable to delete the financial account.');
        }

        abort_unless($deleted === 1, Response::HTTP_NOT_FOUND);

        return response()->noContent();
    }

    private function accountDetails(Account $account): JsonResponse
    {
        return response()->json(['data' => [
            ...$this->accountData($account),
            'opening_balance' => $account->opening_balance,
        ]], headers: ['Cache-Control' => 'private, no-store']);
    }

    private function accountData(Account $account): array
    {
        return [
            'id' => $account->getKey(),
            'name' => $account->name,
            'current_balance' => $account->currentBalance(),
            'status' => 'active',
        ];
    }
}
