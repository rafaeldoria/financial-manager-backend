<?php

namespace App\Http\Controllers;

use App\Modules\Accounts\PublicApi\MovementAccounts;
use App\Modules\Entries\Http\Requests\SaveEntryRequest;
use App\Modules\Entries\PublicApi\Entries;
use Illuminate\Database\QueryException;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final class EntryController
{
    public function __construct(
        private readonly MovementAccounts $accounts,
        private readonly Entries $entries,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $request->validate(['page' => ['sometimes', 'integer', 'min:1', 'max:100000000']]);

        return $this->respond($this->entries->page($request->user()->getAuthIdentifier(), $request->route('type')));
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
        $request->validate(['confirmed' => ['required', 'accepted']]);
        $userId = $request->user()->getAuthIdentifier();
        $type = $request->route('type');

        DB::transaction(function () use ($userId, $type, $entry): void {
            $item = $this->entries->lock($userId, $type, $entry);
            $this->accounts->lockActive($userId, [$item['account_id']]);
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
        // Use a fixed field order so the fingerprint is stable across request encodings.
        ksort($fields);
        $submission = $type === 'expense' && $id === null ? strtolower($request->validated('submission_id')) : null;
        $confirmation = $request->validated('confirmed_balance');

        try {
            return DB::transaction(function () use ($userId, $type, $fields, $id, $submission, $confirmation): JsonResponse {
                if ($submission !== null) {
                    $previous = $this->entries->claimExpenseSubmission($userId, $submission, $fields);
                    if ($previous !== null) {
                        return $this->respond($previous);
                    }
                }

                $original = $id !== null ? $this->entries->lock($userId, $type, $id) : null;
                $accountId = $fields['account_id'];
                $this->accounts->lockActive($userId, [$accountId, $original['account_id'] ?? $accountId]);
                $this->entries->lockCategory($userId, $type, $fields['category_id']);

                if ($type === 'expense' && $fields['actual_date'] !== null) {
                    $today = now(config('app.timezone'))->toDateString();
                    $previousAmount = ($original['account_id'] ?? null) === $accountId
                        && $original['actual_date'] !== null && $original['actual_date'] <= $today
                        ? $original['amount'] : '0.00';
                    $balance = $this->accounts->balanceAfterPayment($userId, $accountId, $fields['amount'], $previousAmount, $today);
                    if ($balance->isNegative() && (string) $balance !== $confirmation) {
                        throw new HttpResponseException(response()->json([
                            'message' => 'Confirm the negative balance before recording this payment.',
                            'code' => 'negative_balance',
                            'resulting_balance' => (string) $balance,
                        ], 422));
                    }
                }

                $item = $this->entries->save($userId, $type, $fields, $id);
                if ($submission !== null) {
                    $this->entries->completeExpenseSubmission($userId, $submission, $item['id']);
                }

                return $this->respond($item, $id === null ? 201 : 200);
            }, 3);
        } catch (QueryException) {
            throw new RuntimeException('Unable to save the financial entry.');
        }
    }

    private function respond(array $data, int $status = 200): JsonResponse
    {
        return response()->json(['data' => $data], $status, ['Cache-Control' => 'private, no-store']);
    }
}
