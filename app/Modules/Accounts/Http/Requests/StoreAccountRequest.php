<?php

namespace App\Modules\Accounts\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

final class StoreAccountRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'opening_balance' => ['bail', 'required', 'string', 'regex:/\A-?(?:0|[1-9][0-9]{0,12})\.[0-9]{2}\z/'],
            'user_id' => ['missing'],
        ];
    }

    public function messages(): array
    {
        return [
            'opening_balance.regex' => 'Enter an opening balance with up to 13 digits before the decimal separator and two decimal places.',
        ];
    }
}
