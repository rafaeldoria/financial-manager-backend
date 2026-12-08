<?php

namespace App\Modules\Accounts\Http\Requests;

use App\Support\BalanceConfirmation;
use App\Support\BusinessDate;
use Illuminate\Foundation\Http\FormRequest;

final class SaveTransferRequest extends FormRequest
{
    public function rules(): array
    {
        $today = BusinessDate::today();

        return [
            'source_account_id' => ['required', 'integer', 'min:1'],
            'destination_account_id' => ['required', 'integer', 'min:1', 'different:source_account_id'],
            'amount' => ['bail', 'required', 'string', 'regex:/\A(?:0|[1-9][0-9]{0,12})\.[0-9]{2}\z/', 'not_in:0.00'],
            'operation_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:1000-01-01', 'before_or_equal:'.$today],
            'submission_id' => $this->isMethod('POST') ? ['required', 'uuid'] : ['missing'],
            ...BalanceConfirmation::RULES,
            'user_id' => ['missing'],
        ];
    }
}
