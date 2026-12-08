<?php

namespace App\Modules\Accounts\Http\Controllers;

use App\Modules\Accounts\Http\Requests\SaveTransferRequest;
use App\Modules\Accounts\Models\Account;
use App\Modules\Accounts\Models\Transfer;
use App\Modules\Accounts\PublicApi\MovementAccounts;
use App\Support\BalanceConfirmation;
use App\Support\BusinessDate;
use App\Support\Submissions;
use Brick\Math\BigDecimal;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class TransferController
{
    public function __construct(private readonly MovementAccounts $accounts) {}

    public function index(Request $request): JsonResponse
    {
        $request->validate(['page' => ['sometimes', 'integer', 'min:1', 'max:100000000']]);
        $transfers = Transfer::forOwner($request->user()->getAuthIdentifier())->orderByDesc('id')->simplePaginate(20);

        return response()->json(['data' => [
            'items' => $transfers->getCollection()->map($this->data(...)),
            'page' => $transfers->currentPage(),
            'has_more' => $transfers->hasMorePages(),
        ]]);
    }

    public function show(Request $request, string $transfer): JsonResponse
    {
        $record = Transfer::forOwner($request->user()->getAuthIdentifier())->findOrFail($transfer);

        return response()->json(['data' => $this->data($record)]);
    }

    public function store(SaveTransferRequest $request): JsonResponse|Response
    {
        return $this->change($request, null, $request->safe()->only(['source_account_id', 'destination_account_id', 'amount', 'operation_date']), $request->validated('confirmed_balances', []), $request->validated('submission_id'));
    }

    public function update(SaveTransferRequest $request, string $transfer): JsonResponse|Response
    {
        return $this->change($request, $transfer, $request->safe()->only(['source_account_id', 'destination_account_id', 'amount', 'operation_date']), $request->validated('confirmed_balances', []));
    }

    public function destroy(Request $request, string $transfer): JsonResponse|Response
    {
        $fields = $request->validate([
            'confirmed' => ['required', 'accepted'],
            ...BalanceConfirmation::RULES,
        ]);

        return $this->change($request, $transfer, null, $fields['confirmed_balances'] ?? []);
    }

    private function change(Request $request, ?string $id, ?array $fields, array $confirmed, ?string $submission = null): JsonResponse|Response
    {
        $userId = $request->user()->getAuthIdentifier();
        if ($submission !== null) {
            // Normalize the fingerprinted details so equal retries match however the client encoded them.
            $fields['source_account_id'] = (int) $fields['source_account_id'];
            $fields['destination_account_id'] = (int) $fields['destination_account_id'];
            ksort($fields);
        }

        return DB::transaction(function () use ($userId, $id, $fields, $confirmed, $submission): JsonResponse|Response {
            if ($submission !== null) {
                $previous = Submissions::claim($userId, $submission, 'transfer', $fields, fn (int $transferId) => Transfer::forOwner($userId)->find($transferId));
                if ($previous !== null) {
                    return response()->json(['data' => $this->data($previous)]);
                }
            }

            $record = $id === null ? new Transfer : Transfer::forOwner($userId)->lockForUpdate()->findOrFail($id);
            $replacement = $fields === null ? null : new Transfer($fields);
            $this->checkBalances($userId, $id === null ? null : $record, $replacement, $confirmed);

            if ($replacement === null) {
                $record->delete();

                return response()->noContent();
            }

            $record->user_id = $userId;
            $record->fill($fields)->save();
            if ($submission !== null) {
                Submissions::complete($userId, $submission, $record->id);
            }

            return response()->json(['data' => $this->data($record)], $id === null ? 201 : 200);
        }, 3);
    }

    private function checkBalances(int|string $userId, ?Transfer $original, ?Transfer $replacement, array $confirmed): void
    {
        $changes = [];
        foreach ([$original, $replacement] as $version) {
            if ($version === null) {
                continue;
            }

            $source = $version->source_account_id;
            $destination = $version->destination_account_id;
            if ($source === $destination) {
                throw ValidationException::withMessages(['destination_account_id' => 'Choose a different destination account.']);
            }

            $changes[$source] ??= BigDecimal::zero();
            $changes[$destination] ??= BigDecimal::zero();
        }

        // Lock every original and replacement account before reading the balance snapshot.
        $accounts = Account::forOwner($userId)->whereKey(array_keys($changes))->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        $errors = [];
        foreach (['source_account_id', 'destination_account_id'] as $field) {
            if ($replacement !== null && ! $this->isActive($accounts->get($replacement->{$field}))) {
                $errors[$field] = 'Choose an active account you own.';
            }
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
        if ($accounts->count() !== count($changes) || $accounts->contains('archived', true)) {
            throw ValidationException::withMessages(['transfer' => 'Reactivate the original accounts before changing this transfer.']);
        }

        $today = BusinessDate::today();
        foreach ([$original, $replacement] as $version) {
            if ($version !== null && $version->operation_date <= $today) {
                $amount = BigDecimal::of($version->amount);
                $effect = $version === $original ? $amount->negated() : $amount;
                $source = $version->source_account_id;
                $destination = $version->destination_account_id;
                $changes[$source] = $changes[$source]->minus($effect);
                $changes[$destination] = $changes[$destination]->plus($effect);
            }
        }

        $this->accounts->confirmBalanceChanges($userId, $changes, $confirmed);
    }

    private function isActive(?Account $account): bool
    {
        return $account !== null && ! $account->archived;
    }

    private function data(Transfer $transfer): array
    {
        return [
            'id' => $transfer->getKey(),
            'source_account_id' => $transfer->source_account_id,
            'destination_account_id' => $transfer->destination_account_id,
            'amount' => $transfer->amount,
            'operation_date' => $transfer->operation_date,
        ];
    }
}
