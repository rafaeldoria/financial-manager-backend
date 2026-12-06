<?php

namespace App\Modules\Entries\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class SaveEntryRequest extends FormRequest
{
    public function rules(): array
    {
        $today = now(config('app.timezone'))->toDateString();

        $expense = $this->route('type') === 'expense';
        $settled = $expense ? 'paid' : 'received';

        return [
            'account_id' => ['required', 'integer', 'min:1'],
            'category_id' => ['required', 'integer', 'min:1'],
            'description' => ['required', 'string', 'max:255'],
            'amount' => ['bail', 'required', 'string', 'regex:/\A(?:0|[1-9][0-9]{0,12})\.[0-9]{2}\z/', 'not_in:0.00'],
            'expected_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:1000-01-01'],
            'status' => [Rule::requiredIf($this->isMethod('PATCH')), Rule::in(['pending', $settled])],
            'actual_date' => ['exclude_unless:status,'.$settled, 'required', 'date_format:Y-m-d', 'after_or_equal:1000-01-01', 'before_or_equal:'.$today],
            'submission_id' => $expense && $this->isMethod('POST') ? ['required', 'uuid'] : ['missing'],
            'confirmed_balance' => $expense ? ['sometimes', 'string', 'regex:/\A-[1-9][0-9]*\.[0-9]{2}\z|\A-0\.(?!00)[0-9]{2}\z/'] : ['missing'],
            'user_id' => ['missing'],
            'type' => ['missing'],
        ];
    }
}
