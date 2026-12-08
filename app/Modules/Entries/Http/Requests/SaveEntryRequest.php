<?php

namespace App\Modules\Entries\Http\Requests;

use App\Support\BalanceConfirmation;
use App\Support\BusinessDate;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class SaveEntryRequest extends FormRequest
{
    public function rules(): array
    {
        $today = BusinessDate::today();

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
            'is_credit_card' => $expense ? ['sometimes', 'boolean'] : ['missing'],
            'purchase_date' => $expense ? ['nullable', 'required_if_accepted:is_credit_card', 'date_format:Y-m-d', 'after_or_equal:1000-01-01'] : ['missing'],
            'submission_id' => $this->isMethod('POST') ? ['required', 'uuid'] : ['missing'],
            'confirmed_balance' => ['sometimes', 'string', 'regex:'.BalanceConfirmation::AMOUNT],
            ...BalanceConfirmation::RULES,
            'user_id' => ['missing'],
            'type' => ['missing'],
        ];
    }

    /**
     * The confirmed resulting balances per account id. A lone `confirmed_balance` confirms the entry's own account.
     *
     * @return array<int|string, string>
     */
    public function confirmedBalances(int $accountId): array
    {
        $confirmed = $this->validated('confirmed_balances', []);
        if ($this->validated('confirmed_balance') !== null) {
            $confirmed[$accountId] = $this->validated('confirmed_balance');
        }

        return $confirmed;
    }
}
