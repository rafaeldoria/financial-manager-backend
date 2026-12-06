<?php

namespace App\Modules\Accounts\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

final class SaveTransferRequest extends FormRequest
{
    public const array CONFIRMATION_RULES = [
        'confirmed_balances' => ['sometimes', 'array'],
        'confirmed_balances.*' => ['required', 'string', 'regex:/\A-(?:0|[1-9][0-9]*)\.[0-9]{2}\z/'],
    ];

    public function rules(): array
    {
        $today = now(config('app.timezone'))->toDateString();

        return [
            'source_account_id' => ['required', 'integer', 'min:1'],
            'destination_account_id' => ['required', 'integer', 'min:1', 'different:source_account_id'],
            'amount' => ['bail', 'required', 'string', 'regex:/\A(?:0|[1-9][0-9]{0,12})\.[0-9]{2}\z/', 'not_in:0.00'],
            'operation_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:1000-01-01', 'before_or_equal:'.$today],
            ...self::CONFIRMATION_RULES,
            'user_id' => ['missing'],
        ];
    }
}
