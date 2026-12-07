<?php

namespace App\Modules\Entries\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

final class RecurrenceRequest extends FormRequest
{
    public function rules(): array
    {
        $creating = $this->route('series') === null;
        $prefix = $creating ? '' : 'replacement.';
        $fields = [
            'type' => ['required', 'in:income,expense'],
            'description' => ['required', 'string', 'max:255'],
            'amount' => ['bail', 'required', 'string', 'regex:/\A(?:0|[1-9][0-9]{0,12})\.[0-9]{2}\z/', 'not_in:0.00'],
            'account_id' => ['required', 'integer', 'min:1'],
            'category_id' => ['required', 'integer', 'min:1'],
            'frequency' => ['required', 'in:weekly,monthly,yearly'],
            'start_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:1000-01-01'],
            'end_date' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:'.$prefix.'start_date'],
        ];

        if ($creating) {
            return [...$fields, 'user_id' => ['missing']];
        }

        $rules = [
            'action' => ['required', 'in:edit,cancel'],
            'replacement' => ['required_if:action,edit', 'prohibited_if:action,cancel', 'array:'.implode(',', array_keys($fields))],
            'token' => [$this->isMethod('PATCH') ? 'required' : 'missing', 'string', 'size:64'],
        ];
        foreach ($fields as $field => $constraints) {
            $rules[$prefix.$field] = ['exclude_unless:action,edit', ...$constraints];
        }

        return $rules;
    }

    public function replacement(): ?array
    {
        $fields = $this->safe()->except(['action', 'token']);
        if ($this->route('series') !== null) {
            $fields = $fields['replacement'] ?? null;
        }
        if ($fields === null) {
            return null;
        }

        $fields['account_id'] = (int) $fields['account_id'];
        $fields['category_id'] = (int) $fields['category_id'];
        $fields['end_date'] ??= null;
        ksort($fields);

        return $fields;
    }
}
