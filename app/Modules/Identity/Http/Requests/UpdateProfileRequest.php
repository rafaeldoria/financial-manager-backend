<?php

namespace App\Modules\Identity\Http\Requests;

use App\Support\BusinessDate;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class UpdateProfileRequest extends FormRequest
{
    /**
     * Every field is optional: an omitted field stays unchanged and null clears it. Laravel's global
     * middleware already trims the text and turns an empty string into null.
     *
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        $text = ['sometimes', 'nullable', 'string', 'max:255'];

        return [
            'full_name' => $text,
            'sex' => ['sometimes', 'nullable', Rule::in(['female', 'male'])],
            'birth_date' => ['bail', 'sometimes', 'nullable', 'date_format:Y-m-d', 'after_or_equal:1900-01-01', 'before_or_equal:'.BusinessDate::today()],
            'city' => $text,
            'state' => $text,
            // The sign-in identity belongs to other flows.
            'email' => ['missing'],
            'password' => ['missing'],
            'email_verified_at' => ['missing'],
            'user_id' => ['missing'],
        ];
    }
}
