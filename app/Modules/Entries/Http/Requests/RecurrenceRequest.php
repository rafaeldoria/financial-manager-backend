<?php

namespace App\Modules\Entries\Http\Requests;

use App\Support\BusinessDate;
use Illuminate\Foundation\Http\FormRequest;

final class RecurrenceRequest extends FormRequest
{
    public const int MAX_START_AGE_YEARS = 10;

    public function rules(): array
    {
        $creating = $this->route('series') === null;
        $prefix = $creating ? '' : 'replacement.';
        // Preparing a series creates every occurrence up to the projection horizon, so a new series starts within a bounded window.
        // An edit only schedules from today on, so it keeps the series' original start.
        $earliest = $creating ? BusinessDate::now()->subYears(self::MAX_START_AGE_YEARS)->toDateString() : '1000-01-01';
        $fields = [
            'type' => ['required', 'in:income,expense'],
            'description' => ['required', 'string', 'max:255'],
            'amount' => ['bail', 'required', 'string', 'regex:/\A(?:0|[1-9][0-9]{0,12})\.[0-9]{2}\z/', 'not_in:0.00'],
            'account_id' => ['required', 'integer', 'min:1'],
            'category_id' => ['required', 'integer', 'min:1'],
            'frequency' => ['required', 'in:weekly,monthly,yearly'],
            'start_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:'.$earliest],
            'end_date' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:'.$prefix.'start_date'],
        ];

        if ($creating) {
            return [...$fields, 'submission_id' => ['required', 'uuid'], 'user_id' => ['missing']];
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
        $fields = $this->safe()->except(['action', 'token', 'submission_id']);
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
