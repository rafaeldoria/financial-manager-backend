<?php

namespace App\Modules\Accounts\Http\Requests;

use App\Modules\Accounts\Models\Account;
use Illuminate\Foundation\Http\FormRequest;

final class SaveAccountRequest extends FormRequest
{
    private ?Account $account = null;

    public function authorize(): bool
    {
        if ($this->isMethod('PATCH')) {
            $this->account();
        }

        return true;
    }

    public function account(): Account
    {
        return $this->account ??= Account::forOwner($this->user()->getAuthIdentifier())
            ->findOrFail((string) $this->route('account'));
    }

    public function rules(): array
    {
        $updating = $this->isMethod('PATCH');

        return [
            'name' => [$updating ? 'required_without:opening_balance' : 'required', 'filled', 'string', 'max:255'],
            'opening_balance' => [
                'bail',
                ...($updating ? ['sometimes'] : []),
                'required',
                'string',
                'regex:/\A-?(?:0|[1-9][0-9]{0,12})\.[0-9]{2}\z/',
            ],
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
