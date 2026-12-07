<?php

namespace App\Modules\Entries\Http\Controllers;

use App\Modules\Entries\Http\Requests\RecurrenceRequest;
use App\Modules\Entries\Models\RecurringSeries;
use App\Modules\Entries\PublicApi\Entries;
use App\Modules\Entries\Schedules\Recurrences;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;

final class RecurrenceController
{
    public function __construct(
        private readonly Entries $entries,
        private readonly Recurrences $recurrences,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $request->validate(['page' => ['sometimes', 'integer', 'min:1', 'max:100000000']]);
        $series = $this->owned($request)->orderByDesc('id')->simplePaginate(20);

        return response()->json(['data' => [
            'items' => $series->getCollection()->map($this->data(...)),
            'page' => $series->currentPage(),
            'has_more' => $series->hasMorePages(),
        ]]);
    }

    public function show(Request $request, string $series): JsonResponse
    {
        return response()->json(['data' => $this->data($this->owned($request)->findOrFail($series))]);
    }

    public function store(RecurrenceRequest $request, Closure $lockAccounts): JsonResponse
    {
        $userId = $request->user()->getAuthIdentifier();
        $fields = $request->replacement();
        $series = $this->write(function () use ($userId, $fields, $lockAccounts): RecurringSeries {
            $lockAccounts($userId, [$fields['account_id']]);
            $this->entries->lockCategory($userId, $fields['type'], $fields['category_id']);
            $series = new RecurringSeries($fields);
            $series->user_id = $userId;
            $series->next_date = $fields['start_date'];
            $series->save();

            return $series->refresh();
        });

        return response()->json(['data' => $this->data($series)], 201);
    }

    public function occurrences(Request $request, string $series, Closure $lockAccounts): JsonResponse
    {
        $fields = $request->validate([
            'through' => ['required', 'date_format:Y-m-d', 'after_or_equal:1000-01-01'],
            'page' => ['sometimes', 'integer', 'min:1', 'max:100000000'],
        ]);
        $through = $fields['through'];
        $data = $this->write(function () use ($request, $series, $through, $fields, $lockAccounts): array {
            $record = $this->owned($request)->lockForUpdate()->findOrFail($series);
            if ($record->next_date !== null && $record->next_date <= $through) {
                $userId = $request->user()->getAuthIdentifier();
                $lockAccounts($userId, [$record->account_id]);
                $this->recurrences->resolve($record, $userId, $through, limit: 120);
            }

            $items = $this->recurrences->occurrences($record)
                ->whereRaw('COALESCE(actual_date, expected_date) <= ?', [$through])
                ->orderBy('expected_date')->orderBy('id')->simplePaginate(20, page: $fields['page'] ?? 1);

            return [
                'items' => $items->getCollection()->map($this->entries->entryData(...)),
                'page' => $items->currentPage(),
                'has_more' => $items->hasMorePages(),
                'complete' => $record->next_date === null || $record->next_date > $through,
            ];
        });

        return response()->json(['data' => $data]);
    }

    public function preview(RecurrenceRequest $request, string $series): JsonResponse
    {
        $data = DB::transaction(function () use ($request, $series): array {
            $record = $this->owned($request)->findOrFail($series);
            $replacement = $request->replacement();
            $this->validateChange($record, $replacement);
            $today = now(config('app.timezone'))->toDateString();

            return $this->recurrences->preview($record, $this->recurrences->affected($record, $today, false), $today, $replacement);
        });

        return response()->json(['data' => $data]);
    }

    public function update(RecurrenceRequest $request, string $series, Closure $lockAccounts): JsonResponse
    {
        $updated = $this->write(function () use ($request, $series, $lockAccounts): RecurringSeries {
            $record = $this->owned($request)->lockForUpdate()->findOrFail($series);
            $replacement = $request->replacement();
            $this->validateChange($record, $replacement);
            $today = now(config('app.timezone'))->toDateString();
            $affected = $this->recurrences->affected($record, $today, true);
            $accountIds = [$record->account_id, ...$affected->pluck('account_id')->all()];
            if ($replacement !== null) {
                $accountIds[] = $replacement['account_id'];
            }
            $userId = $request->user()->getAuthIdentifier();
            $lockAccounts($userId, array_values(array_unique($accountIds)));
            $today = now(config('app.timezone'))->toDateString();
            $affected = $affected->filter(fn ($entry) => $entry->expected_date >= $today)->values();
            $preview = $this->recurrences->preview($record, $affected, $today, $replacement);
            if ($preview['token'] !== $request->validated('token')) {
                throw ValidationException::withMessages(['token' => 'The affected occurrences changed. Review a new preview before confirming.']);
            }
            if ($replacement !== null) {
                $this->entries->lockCategory($userId, $record->type, $replacement['category_id']);
            }
            $this->recurrences->replace($record, $userId, $affected, $today, $replacement);

            return $record;
        });

        return response()->json(['data' => $this->data($updated)]);
    }

    private function validateChange(RecurringSeries $series, ?array $replacement): void
    {
        if ($series->cancelled) {
            throw ValidationException::withMessages(['action' => 'This series is already cancelled.']);
        }
        if ($replacement !== null && $replacement['type'] !== $series->type) {
            throw ValidationException::withMessages(['replacement.type' => 'The series keeps its original entry type.']);
        }
        $yesterday = now(config('app.timezone'))->subDay()->toDateString();
        if ($series->next_date !== null && $series->next_date <= $yesterday) {
            throw ValidationException::withMessages(['action' => "Generate the occurrences through {$yesterday} before changing this series."]);
        }
    }

    /** @return Builder<RecurringSeries> */
    private function owned(Request $request): Builder
    {
        return RecurringSeries::forOwner($request->user()->getAuthIdentifier());
    }

    /**
     * @template T
     *
     * @param  callable(): T  $operation
     * @return T
     */
    private function write(callable $operation): mixed
    {
        try {
            return DB::transaction($operation, 3);
        } catch (QueryException) {
            throw new RuntimeException('Unable to change the recurring series.');
        }
    }

    private function data(RecurringSeries $series): array
    {
        return [
            'id' => $series->id,
            'type' => $series->type,
            'description' => $series->description,
            'amount' => $series->amount,
            'account_id' => $series->account_id,
            'category_id' => $series->category_id,
            'frequency' => $series->frequency,
            'start_date' => $series->start_date,
            'end_date' => $series->end_date,
            'cancelled' => $series->cancelled,
        ];
    }
}
