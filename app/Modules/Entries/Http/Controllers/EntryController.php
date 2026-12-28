<?php

namespace App\Modules\Entries\Http\Controllers;

use App\Modules\Entries\Http\Requests\ListEntriesRequest;
use App\Modules\Entries\Http\Requests\SaveEntryRequest;
use App\Modules\Entries\PublicApi\Entries;
use App\Modules\Entries\PublicApi\EntryAccounts;
use App\Support\BalanceConfirmation;
use App\Support\Submissions;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

final class EntryController
{
    public function __construct(
        private readonly EntryAccounts $accounts,
        private readonly Entries $entries,
    ) {}

    public function index(ListEntriesRequest $request): JsonResponse
    {
        $userId = $request->user()->getAuthIdentifier();
        $perPage = (int) ($request->validated('per_page') ?? Entries::PER_PAGE);

        return $this->respond($this->entries->page($userId, $request->route('type'), $request->filters(), $perPage));
    }

    public function show(Request $request, string $entry): JsonResponse
    {
        return $this->respond($this->entries->find($request->user()->getAuthIdentifier(), $request->route('type'), $entry));
    }

    public function store(SaveEntryRequest $request): JsonResponse
    {
        return $this->save($request);
    }

    public function update(SaveEntryRequest $request, string $entry): JsonResponse
    {
        return $this->save($request, $entry);
    }

    public function destroy(Request $request, string $entry): Response
    {
        $fields = $request->validate(['confirmed' => ['required', 'accepted'], ...BalanceConfirmation::RULES]);
        $userId = $request->user()->getAuthIdentifier();
        $type = $request->route('type');

        DB::transaction(function () use ($userId, $type, $entry, $fields): void {
            $item = $this->entries->lock($userId, $type, $entry);
            $this->accounts->lockActive($userId, [$item['account_id']]);
            $this->accounts->confirmBalanceChanges($userId, $this->entries->balanceChanges($type, $item, null), $fields['confirmed_balances'] ?? []);
            $this->entries->delete($userId, $type, $entry);
        }, 3);

        return response()->noContent();
    }

    private function save(SaveEntryRequest $request, ?string $id = null): JsonResponse
    {
        $userId = $request->user()->getAuthIdentifier();
        $type = $request->route('type');
        $fields = [
            'account_id' => (int) $request->validated('account_id'),
            'category_id' => (int) $request->validated('category_id'),
            ...$request->safe()->only(['amount', 'description', 'expected_date']),
            'actual_date' => $request->validated('actual_date'),
        ];
        if ($type === 'expense' && ($request->has('is_credit_card') || $request->has('purchase_date'))) {
            $fields['is_credit_card'] = $request->boolean('is_credit_card');
            $fields['purchase_date'] = $request->validated('purchase_date');
        }
        // Added only when sent, so a submission made before this field existed keeps its fingerprint.
        $method = $request->validated('payment_method');
        if ($method !== null) {
            $fields['is_credit_card'] = $method === 'credit_card';
            $fields['payment_method'] = $method === 'credit_card' ? null : $method;
        }
        // Use a fixed field order so the fingerprint is stable across request encodings.
        ksort($fields);
        $submission = $id === null ? $request->validated('submission_id') : null;
        $confirmed = $request->confirmedBalances($fields['account_id']);

        return DB::transaction(function () use ($userId, $type, $fields, $method, $id, $submission, $confirmed): JsonResponse {
            if ($submission !== null) {
                $previous = Submissions::claim($userId, $submission, $type, $fields, fn (int $entryId) => $this->entries->findOrNull($userId, $type, $entryId));
                if ($previous !== null) {
                    return $this->respond($previous);
                }
            }

            $original = $id !== null ? $this->entries->lock($userId, $type, $id) : null;
            $this->accounts->lockActive($userId, [$fields['account_id'], $original['account_id'] ?? $fields['account_id']]);
            // The account needs a card only when this request makes a new pairing of card payment and account,
            // so an existing card expense stays editable on an account without card settings.
            if ($method === 'credit_card' && ($original === null || ! $original['is_credit_card'] || $original['account_id'] !== $fields['account_id'])) {
                $this->accounts->requireCreditCard($userId, $fields['account_id']);
            }
            $this->entries->lockCategory($userId, $type, $fields['category_id']);
            $this->accounts->confirmBalanceChanges($userId, $this->entries->balanceChanges($type, $original, $fields), $confirmed);

            $item = $this->entries->save($userId, $type, $fields, $id);
            if ($submission !== null) {
                Submissions::complete($userId, $submission, $item['id']);
            }

            return $this->respond($item, $id === null ? 201 : 200);
        }, 3);
    }

    private function respond(array $data, int $status = 200): JsonResponse
    {
        return response()->json(['data' => $data], $status, ['Cache-Control' => 'private, no-store']);
    }
}
