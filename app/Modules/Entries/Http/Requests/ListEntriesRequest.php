<?php

namespace App\Modules\Entries\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

final class ListEntriesRequest extends FormRequest
{
    private const DATE = ['bail', 'nullable', 'date_format:Y-m-d', 'after_or_equal:1000-01-01'];

    /** Only the expense list is filtered and resized. Income ignores these parameters. */
    public function rules(): array
    {
        $rules = ['page' => ['sometimes', 'integer', 'min:1', 'max:100000000']];

        if ($this->route('type') !== 'expense') {
            return $rules;
        }

        return [
            ...$rules,
            'per_page' => ['sometimes', 'integer', 'in:10,25,50,100'],
            'search' => ['nullable', 'string', 'max:100'],
            'account_id' => ['nullable', 'integer', 'min:1'],
            'category_id' => ['nullable', 'integer', 'min:1'],
            'status' => ['nullable', 'in:pending,paid'],
            'purchase_from' => self::DATE,
            'purchase_to' => $this->rangeEnd('purchase_from'),
            'expected_from' => self::DATE,
            'expected_to' => $this->rangeEnd('expected_from'),
        ];
    }

    /** The names the form shows, so a refusal reads the same way. */
    public function attributes(): array
    {
        return [
            'purchase_from' => 'purchase date from',
            'purchase_to' => 'purchase date to',
            'expected_from' => 'due date from',
            'expected_to' => 'due date to',
        ];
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

    /** A range may be open at either end, so the order is checked only when the start is given. */
    private function rangeEnd(string $start): array
    {
        return $this->filled($start) ? [...self::DATE, 'after_or_equal:'.$start] : self::DATE;
    }
}
