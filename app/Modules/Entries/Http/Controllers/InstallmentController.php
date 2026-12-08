<?php

namespace App\Modules\Entries\Http\Controllers;

use App\Modules\Entries\Http\Requests\InstallmentRequest;
use App\Modules\Entries\Models\InstallmentPlan;
use App\Modules\Entries\PublicApi\Entries;
use App\Modules\Entries\PublicApi\EntryAccounts;
use App\Modules\Entries\Schedules\Installments;
use App\Support\BusinessDate;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class InstallmentController
{
    public function __construct(
        private readonly EntryAccounts $accounts,
        private readonly Entries $entries,
        private readonly Installments $installments,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $request->validate(['page' => ['sometimes', 'integer', 'min:1', 'max:100000000']]);
        $plans = $this->owned($request)->orderByDesc('id')->simplePaginate(20);

        return response()->json(['data' => [
            'items' => $plans->getCollection()->map($this->data(...))->values(),
            'page' => $plans->currentPage(),
            'has_more' => $plans->hasMorePages(),
        ]]);
    }

    public function show(Request $request, string $plan): JsonResponse
    {
        return response()->json(['data' => $this->data($this->owned($request)->findOrFail($plan))]);
    }

    public function items(Request $request, string $plan): JsonResponse
    {
        $fields = $request->validate([
            'through' => ['required', 'date_format:Y-m-d', 'after_or_equal:1000-01-01'],
            'page' => ['sometimes', 'integer', 'min:1', 'max:100000000'],
        ]);
        $record = $this->owned($request)->findOrFail($plan);
        $items = $this->installments->items($record)
            ->datedThrough($fields['through'])
            ->orderBy('expected_date')->orderBy('id')->simplePaginate(20, page: $fields['page'] ?? 1);

        return response()->json(['data' => [
            'items' => $items->getCollection()->map($this->entries->entryData(...))->values(),
            'page' => $items->currentPage(),
            'has_more' => $items->hasMorePages(),
        ]]);
    }

    public function store(InstallmentRequest $request): JsonResponse
    {
        $userId = $request->user()->getAuthIdentifier();
        $fields = $request->fields();
        $submission = $request->validated('submission_id');

        try {
            $plan = DB::transaction(function () use ($userId, $fields, $submission): InstallmentPlan {
                $this->accounts->lockActive($userId, [$fields['account_id']]);
                $this->entries->lockCategory($userId, 'expense', $fields['category_id']);

                return $this->installments->create($userId, $fields, $submission);
            }, 3);
        } catch (UniqueConstraintViolationException $exception) {
            // Only a duplicate submission key is a replay; any other duplicate is a real failure.
            $plan = InstallmentPlan::forOwner($userId)->where('submission_id', $submission)->first();
            if ($plan === null) {
                throw $exception;
            }
            if (! $this->sameFields($plan, $fields)) {
                throw ValidationException::withMessages(['submission_id' => 'This submission was already used for a different purchase.']);
            }
        }

        return response()->json(['data' => $this->data($plan)], 201);
    }

    public function preview(InstallmentRequest $request, string $plan): JsonResponse
    {
        $data = DB::transaction(function () use ($request, $plan): array {
            $record = $this->owned($request)->findOrFail($plan);
            $today = BusinessDate::today();

            return $this->installments->preview(
                $record,
                $this->installments->affected($record, $today, false),
                $today,
                $request->fields(),
            );
        });

        return response()->json(['data' => $data]);
    }

    public function update(InstallmentRequest $request, string $plan): JsonResponse
    {
        $updated = DB::transaction(function () use ($request, $plan): InstallmentPlan {
            $userId = $request->user()->getAuthIdentifier();
            $record = $this->owned($request)->lockForUpdate()->findOrFail($plan);
            $today = BusinessDate::today();
            $replacement = $request->fields();
            $affected = $this->installments->affected($record, $today, true);

            $accountIds = [$record->account_id, ...$affected->pluck('account_id')->all()];
            if ($replacement !== null) {
                $accountIds[] = $replacement['account_id'];
            }
            $this->accounts->lockActive($userId, array_values(array_unique($accountIds)));
            if ($replacement !== null) {
                $this->entries->lockCategory($userId, 'expense', $replacement['category_id']);
            }

            $preview = $this->installments->preview($record, $affected, $today, $replacement);
            if ($preview['token'] !== $request->validated('token')) {
                throw ValidationException::withMessages(['token' => 'The affected installments changed. Review a new preview before confirming.']);
            }

            $this->installments->replace($record, $userId, $affected, $replacement);

            return $record;
        }, 3);

        return response()->json(['data' => $this->data($updated)]);
    }

    /** @return Builder<InstallmentPlan> */
    private function owned(Request $request): Builder
    {
        return InstallmentPlan::forOwner($request->user()->getAuthIdentifier());
    }

    private function sameFields(InstallmentPlan $plan, array $fields): bool
    {
        return $plan->description === $fields['description']
            && $plan->account_id === $fields['account_id']
            && $plan->category_id === $fields['category_id']
            && $plan->total_amount === $fields['total_amount']
            && $plan->installment_count === $fields['installment_count']
            && $plan->first_date === $fields['first_date']
            && $plan->is_credit_card === $fields['is_credit_card']
            && $plan->purchase_date === $fields['purchase_date'];
    }

    private function data(InstallmentPlan $plan): array
    {
        return [
            'id' => $plan->id,
            'description' => $plan->description,
            'total_amount' => $plan->total_amount,
            'installment_count' => $plan->installment_count,
            'first_date' => $plan->first_date,
            'account_id' => $plan->account_id,
            'category_id' => $plan->category_id,
            'is_credit_card' => $plan->is_credit_card,
            'purchase_date' => $plan->purchase_date,
        ];
    }
}
