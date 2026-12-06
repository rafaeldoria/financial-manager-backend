<?php

namespace App\Modules\Accounts\Http\Controllers;

use App\Modules\Accounts\AccountMovements;
use App\Modules\Accounts\Http\Requests\SaveAccountRequest;
use App\Modules\Accounts\Models\Account;
use Brick\Math\BigDecimal;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;

final class AccountController
{
    public function __construct(private readonly AccountMovements $movements) {}

    public function index(Request $request): JsonResponse
    {
        $userId = $request->user()->getAuthIdentifier();

        try {
            $data = DB::transaction(function () use ($userId) {
                $accounts = Account::forOwner($userId)->orderByDesc('id')->get();
                $facts = $this->movements->forAccounts($userId, $accounts->modelKeys(), $this->today());

                return $accounts->map(fn (Account $account) => $this->accountData($account, $facts[$account->getKey()] ?? null));
            });
        } catch (QueryException) {
            throw new RuntimeException('Unable to list financial accounts.');
        }

        return response()->json(['data' => $data], headers: ['Cache-Control' => 'private, no-store']);
    }

    public function store(SaveAccountRequest $request): JsonResponse
    {
        $account = new Account($request->safe()->only(['name', 'opening_balance']));
        $account->user_id = $request->user()->getAuthIdentifier();

        try {
            $account->save();
            $account->refresh();
        } catch (QueryException) {
            throw new RuntimeException('Unable to create the financial account.');
        }

        return response()->json(['data' => $this->accountData($account, null)], Response::HTTP_CREATED);
    }

    public function show(Request $request, string $account): JsonResponse
    {
        $userId = $request->user()->getAuthIdentifier();

        return DB::transaction(function () use ($userId, $account): JsonResponse {
            $ownedAccount = Account::forOwner($userId)->findOrFail($account);
            $facts = $this->movements->forAccounts($userId, [(int) $account], $this->today());

            return $this->details($ownedAccount, $facts[(int) $account] ?? null);
        });
    }

    public function update(SaveAccountRequest $request, string $account): JsonResponse
    {
        $fields = $request->safe()->only(['name', 'opening_balance']);

        return $this->withLockedAccount($request, $account, function (Account $owned, ?array $facts) use ($fields): JsonResponse {
            if ($facts !== null && array_key_exists('opening_balance', $fields)) {
                throw ValidationException::withMessages(['opening_balance' => 'The opening balance cannot change while the account has financial movements.']);
            }

            $owned->fill($fields)->save();
            $owned->refresh();

            return $this->details($owned, $facts);
        });
    }

    public function destroy(Request $request, string $account): Response
    {
        return $this->withLockedAccount($request, $account, function (Account $owned, ?array $facts): Response {
            if ($facts !== null) {
                throw ValidationException::withMessages(['account' => 'This account has financial movements and cannot be deleted.']);
            }

            $owned->delete();

            return response()->noContent();
        });
    }

    public function archive(Request $request, string $account): JsonResponse
    {
        return $this->withLockedAccount($request, $account, function (Account $owned, ?array $facts): JsonResponse {
            if ($owned->archived || $facts === null || $facts['pending'] || ! $this->balance($owned, $facts)->isZero()) {
                throw ValidationException::withMessages(['account' => 'Only an active account with financial movements, a zero current balance and no pending entries can be archived.']);
            }

            $owned->archived = true;
            $owned->save();

            return $this->details($owned, $facts);
        });
    }

    public function reactivate(Request $request, string $account): JsonResponse
    {
        return $this->withLockedAccount($request, $account, function (Account $owned, ?array $facts): JsonResponse {
            if (! $owned->archived) {
                throw ValidationException::withMessages(['account' => 'Only an archived account can be reactivated.']);
            }

            $owned->archived = false;
            $owned->save();

            return $this->details($owned, $facts);
        });
    }

    /**
     * @template T of JsonResponse|Response
     *
     * @param  callable(Account, ?array): T  $operation
     * @return T
     */
    private function withLockedAccount(Request $request, string $account, callable $operation): JsonResponse|Response
    {
        $userId = $request->user()->getAuthIdentifier();

        try {
            return DB::transaction(function () use ($userId, $account, $operation) {
                $owned = Account::forOwner($userId)->lockForUpdate()->findOrFail($account);
                $facts = $this->movements->forAccounts($userId, [(int) $account], $this->today());

                return $operation($owned, $facts[(int) $account] ?? null);
            }, 3);
        } catch (QueryException) {
            throw new RuntimeException('Unable to change the financial account.');
        }
    }

    private function details(Account $account, ?array $facts): JsonResponse
    {
        return response()->json(['data' => [
            ...$this->accountData($account, $facts),
            'opening_balance' => $account->opening_balance,
            'opening_balance_editable' => $facts === null,
        ]], headers: ['Cache-Control' => 'private, no-store']);
    }

    private function accountData(Account $account, ?array $facts): array
    {
        $balance = $this->balance($account, $facts);

        return [
            'id' => $account->getKey(),
            'name' => $account->name,
            'current_balance' => (string) $balance,
            'status' => $account->archived ? 'archived' : 'active',
            'can_archive' => ! $account->archived && $facts !== null && ! $facts['pending'] && $balance->isZero(),
        ];
    }

    private function balance(Account $account, ?array $facts): BigDecimal
    {
        return $account->balanceWith($facts['total'] ?? '0.00');
    }

    private function today(): string
    {
        return now(config('app.timezone'))->toDateString();
    }
}
