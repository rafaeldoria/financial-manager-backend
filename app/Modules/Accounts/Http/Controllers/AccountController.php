<?php

namespace App\Modules\Accounts\Http\Controllers;

use App\Modules\Accounts\AccountMovements;
use App\Modules\Accounts\CardDueDate;
use App\Modules\Accounts\Http\Requests\SaveAccountRequest;
use App\Modules\Accounts\Models\Account;
use App\Support\BusinessDate;
use Brick\Math\BigDecimal;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class AccountController
{
    private const array FIELDS = ['name', 'opening_balance', 'has_credit_card', 'card_due_day', 'card_best_purchase_day'];

    public function __construct(private readonly AccountMovements $movements) {}

    public function index(Request $request): JsonResponse
    {
        $userId = $request->user()->getAuthIdentifier();

        $data = DB::transaction(function () use ($userId) {
            $accounts = Account::forOwner($userId)->orderByDesc('id')->get();
            $facts = $this->movements->forAccounts($userId, $accounts->modelKeys(), BusinessDate::today());

            return $accounts->map(fn (Account $account) => $this->accountData($account, $facts[$account->getKey()] ?? null));
        });

        return response()->json(['data' => $data], headers: ['Cache-Control' => 'private, no-store']);
    }

    public function store(SaveAccountRequest $request): JsonResponse
    {
        $account = new Account($request->safe()->only(self::FIELDS));
        $account->user_id = $request->user()->getAuthIdentifier();
        $this->requireCardDays($account);

        $account->save();
        $account->refresh();

        return response()->json(['data' => $this->accountData($account, null)], Response::HTTP_CREATED);
    }

    public function show(Request $request, string $account): JsonResponse
    {
        $userId = $request->user()->getAuthIdentifier();

        return DB::transaction(function () use ($userId, $account): JsonResponse {
            $ownedAccount = Account::forOwner($userId)->findOrFail($account);
            $facts = $this->movements->forAccounts($userId, [(int) $account], BusinessDate::today());

            return $this->details($ownedAccount, $facts[(int) $account] ?? null);
        });
    }

    public function update(SaveAccountRequest $request, string $account): JsonResponse
    {
        $fields = $request->safe()->only(self::FIELDS);

        return $this->withLockedAccount($request, $account, function (Account $owned, ?array $facts) use ($fields): JsonResponse {
            if ($facts !== null && array_key_exists('opening_balance', $fields)) {
                throw ValidationException::withMessages(['opening_balance' => 'The opening balance cannot change while the account has financial movements.']);
            }

            $owned->fill($fields);
            $this->requireCardDays($owned);
            $owned->save();
            $owned->refresh();

            return $this->details($owned, $facts);
        });
    }

    /** The due date the account's card settings suggest for a purchase. Nothing is saved. */
    public function cardDueDate(Request $request, string $account): JsonResponse
    {
        $owned = Account::forOwner($request->user()->getAuthIdentifier())->findOrFail($account);
        $date = $request->validate(['purchase_date' => ['bail', 'required', 'date_format:Y-m-d', 'after_or_equal:1000-01-01']])['purchase_date'];

        if (! $owned->has_credit_card) {
            throw ValidationException::withMessages(['account' => 'This account has no credit card.']);
        }

        return response()->json(['data' => [
            'due_date' => CardDueDate::for($date, $owned->card_due_day, $owned->card_best_purchase_day),
        ]], headers: ['Cache-Control' => 'private, no-store']);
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

        return DB::transaction(function () use ($userId, $account, $operation) {
            $owned = Account::forOwner($userId)->lockForUpdate()->findOrFail($account);
            $facts = $this->movements->forAccounts($userId, [(int) $account], BusinessDate::today());

            return $operation($owned, $facts[(int) $account] ?? null);
        }, 3);
    }

    private function requireCardDays(Account $account): void
    {
        if (! $account->has_credit_card) {
            return;
        }

        $errors = [];
        if ($account->card_due_day === null) {
            $errors['card_due_day'] = 'Enter the due day of the credit card.';
        }
        if ($account->card_best_purchase_day === null) {
            $errors['card_best_purchase_day'] = 'Enter the best purchase day of the credit card.';
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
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
            'has_credit_card' => (bool) $account->has_credit_card,
            'card_due_day' => $account->card_due_day,
            'card_best_purchase_day' => $account->card_best_purchase_day,
        ];
    }

    private function balance(Account $account, ?array $facts): BigDecimal
    {
        return $account->balanceWith($facts['total'] ?? '0.00');
    }
}
