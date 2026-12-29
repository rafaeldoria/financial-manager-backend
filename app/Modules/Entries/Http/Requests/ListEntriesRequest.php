<?php

namespace App\Modules\Entries\Http\Requests;

use App\Support\DateRange;
use App\Support\PageSize;
use Illuminate\Foundation\Http\FormRequest;

final class ListEntriesRequest extends FormRequest
{
    /** Only the expense list is filtered and resized. Income ignores these parameters. */
    public function rules(): array
    {
        $rules = ['page' => ['sometimes', 'integer', 'min:1', 'max:100000000']];

        if ($this->route('type') !== 'expense') {
            return $rules;
        }

        return [
            ...$rules,
            'per_page' => PageSize::RULE,
            'search' => ['nullable', 'string', 'max:100'],
            'account_id' => ['nullable', 'integer', 'min:1'],
            'category_id' => ['nullable', 'integer', 'min:1'],
            'status' => ['nullable', 'in:pending,paid'],
            ...DateRange::rules($this, 'purchase'),
            ...DateRange::rules($this, 'expected'),
        ];
    }

    /** The names the form shows, so a refusal reads the same way. */
    public function attributes(): array
    {
        return [...DateRange::attributes('purchase', 'purchase date'), ...DateRange::attributes('expected', 'due date')];
    }

    /**
     * The filters in use. An empty parameter is no filter.
     *
     * @return array{search?: string, account_id?: int, category_id?: int, status?: string, purchase_from?: string, purchase_to?: string, expected_from?: string, expected_to?: string}
     */
    public function filters(): array
    {
        return array_filter(
            array_diff_key($this->validated(), ['page' => 1, 'per_page' => 1]),
            fn (mixed $value): bool => $value !== null && $value !== '',
        );
    }
}
