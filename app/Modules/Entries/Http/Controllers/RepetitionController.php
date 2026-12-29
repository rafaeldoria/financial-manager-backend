<?php

namespace App\Modules\Entries\Http\Controllers;

use App\Modules\Entries\Http\Requests\RepetitionRequest;
use App\Modules\Entries\PublicApi\Entries;
use App\Modules\Entries\PublicApi\EntryAccounts;
use App\Modules\Entries\Schedules\Repetitions;
use App\Support\Submissions;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class RepetitionController
{
    public function __construct(
        private readonly EntryAccounts $accounts,
        private readonly Entries $entries,
        private readonly Repetitions $repetitions,
    ) {}

    public function preview(RepetitionRequest $request, string $entry): JsonResponse
    {
        $userId = $request->user()->getAuthIdentifier();
        $source = $this->entries->find($userId, 'expense', $entry);

        return $this->respond($this->repetitions->preview($userId, $source, (int) $request->validated('count')));
    }

    public function store(RepetitionRequest $request, string $entry): JsonResponse
    {
        $userId = $request->user()->getAuthIdentifier();
        $count = (int) $request->validated('count');
        $submission = $request->validated('submission_id');
        $fields = ['count' => $count, 'entry_id' => (int) $entry];

        DB::transaction(function () use ($userId, $entry, $count, $submission, $fields, $request): void {
            // A replay creates nothing and reads nothing: the original may have changed or be gone by now.
            if (Submissions::claim($userId, $submission, 'expense_repetition', $fields, fn () => true) !== null) {
                return;
            }

            $source = $this->entries->lock($userId, 'expense', $entry);
            $this->accounts->lockActive($userId, [$source['account_id']]);
            $this->entries->lockCategory($userId, 'expense', $source['category_id']);
            // Read under the locks, so a repetition committed by another request changes the token.
            $preview = $this->repetitions->preview($userId, $source, $count);
            if (! hash_equals($preview['token'], $request->validated('token'))) {
                throw ValidationException::withMessages(['token' => 'This expense or its repetitions changed. Review a new preview before confirming.']);
            }

            $this->repetitions->create($userId, $source, $preview['occurrences']);
            Submissions::complete($userId, $submission, $source['id']);
        }, 3);

        // The same answer for the first request and for its replays.
        return $this->respond(['source_id' => (int) $entry, 'count' => $count], 201);
    }

    private function respond(array $data, int $status = 200): JsonResponse
    {
        return response()->json(['data' => $data], $status, ['Cache-Control' => 'private, no-store']);
    }
}
