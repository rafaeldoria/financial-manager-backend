<?php

namespace App\Modules\Entries\Http\Requests;

use App\Support\BalanceConfirmation;
use App\Support\BusinessDate;
use App\Support\DateRange;
use Illuminate\Foundation\Http\FormRequest;

final class BulkPaymentRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'submission_id' => ['required', 'uuid'],
            'account_id' => ['required', 'integer', 'min:1'],
            'month' => ['required', 'date_format:Y-m'],
            'category_id' => ['sometimes', 'integer', 'min:1'],
            'search' => ['sometimes', 'nullable', 'string', 'max:100'],
            ...DateRange::rules($this, 'purchase'),
            'expected_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:1000-01-01'],
            'actual_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:1000-01-01', 'before_or_equal:'.BusinessDate::today()],
            'expense_ids' => ['required', 'array', 'min:1', 'max:500'],
            'expense_ids.*' => ['required', 'integer', 'min:1', 'distinct'],
            'count' => ['required', 'integer', 'min:1'],
            'total' => ['required', 'string', 'regex:/\A(?:0|[1-9][0-9]{0,12})\.[0-9]{2}\z/', 'not_in:0.00'],
            ...BalanceConfirmation::RULES,
        ];
    }

    public function attributes(): array
    {
        return DateRange::attributes('purchase', 'purchase date');
    }
}
