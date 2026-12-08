<?php

namespace App\Modules\Entries\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

final class InstallmentRequest extends FormRequest
{
    public function rules(): array
    {
        $creating = $this->route('plan') === null;
        $fields = [
            'description' => ['required', 'string', 'max:255'],
            'account_id' => ['required', 'integer', 'min:1'],
            'category_id' => ['required', 'integer', 'min:1'],
        ];

        if ($creating) {
            return [
                ...$fields,
                'total_amount' => ['bail', 'required', 'string', 'regex:/\A(?:0|[1-9][0-9]{0,12})\.[0-9]{2}\z/', 'not_in:0.00'],
                'installment_count' => ['required', 'integer', 'between:1,120'],
                'first_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:1000-01-01', 'before_or_equal:8990-01-01'],
                'is_credit_card' => ['sometimes', 'boolean'],
                'purchase_date' => ['nullable', 'required_if_accepted:is_credit_card', 'date_format:Y-m-d', 'after_or_equal:1000-01-01'],
                'submission_id' => ['required', 'uuid'],
            ];
        }

        return [
            'action' => ['required', 'in:edit,cancel'],
            'replacement' => ['required_if:action,edit', 'prohibited_if:action,cancel', 'array:description,account_id,category_id'],
            'replacement.description' => ['exclude_unless:action,edit', ...$fields['description']],
            'replacement.account_id' => ['exclude_unless:action,edit', ...$fields['account_id']],
            'replacement.category_id' => ['exclude_unless:action,edit', ...$fields['category_id']],
            'token' => [$this->isMethod('PATCH') ? 'required' : 'missing', 'string', 'size:64'],
        ];
    }

    /** @return list<callable(Validator): void> */
    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($this->route('plan') !== null || $validator->errors()->hasAny(['total_amount', 'installment_count'])) {
                return;
            }
            $cents = (int) str_replace('.', '', (string) $this->input('total_amount'));
            if ($cents < (int) $this->input('installment_count')) {
                $validator->errors()->add('total_amount', 'The total must cover at least one cent per installment.');
            }
        }];
    }

    /** Plan-level fields for creation, or the edit replacement, with integer ids. */
    public function fields(): ?array
    {
        if ($this->route('plan') === null) {
            $fields = $this->safe()->only(['description', 'account_id', 'category_id', 'total_amount', 'installment_count', 'first_date']);

            $card = $this->boolean('is_credit_card');

            return [...$fields, 'account_id' => (int) $fields['account_id'], 'category_id' => (int) $fields['category_id'], 'installment_count' => (int) $fields['installment_count'],
                'is_credit_card' => $card, 'purchase_date' => $this->validated('purchase_date')];
        }

        $replacement = $this->safe()->input('replacement');

        return $replacement === null ? null : [
            'description' => $replacement['description'],
            'account_id' => (int) $replacement['account_id'],
            'category_id' => (int) $replacement['category_id'],
        ];
    }
}
