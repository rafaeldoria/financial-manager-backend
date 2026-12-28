<?php

namespace App\Modules\Accounts\Http\Requests;

use App\Modules\Accounts\Models\Account;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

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
        // Both days are required only while the card is on, which depends on the stored settings too.
        // The controller checks that under the account lock.
        $day = ['sometimes', 'nullable', 'integer', 'between:1,31'];

        return [
            // By presence, not `required_without_all`, which would ignore a day sent as null to clear it.
            'name' => [Rule::requiredIf(! $updating || ! $this->hasAny(['opening_balance', 'has_credit_card', 'card_due_day', 'card_best_purchase_day'])), 'filled', 'string', 'max:255'],
            'opening_balance' => [
                'bail',
                ...($updating ? ['sometimes'] : []),
                'required',
                'string',
                'regex:/\A-?(?:0|[1-9][0-9]{0,12})\.[0-9]{2}\z/',
            ],
            'has_credit_card' => ['sometimes', 'boolean'],
            'card_due_day' => $day,
            'card_best_purchase_day' => $day,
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
