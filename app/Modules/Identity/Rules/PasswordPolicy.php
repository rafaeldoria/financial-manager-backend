<?php

namespace App\Modules\Identity\Rules;

use Closure;
use Illuminate\Validation\Rules\Password;

final class PasswordPolicy
{
    /**
     * @return array<int, mixed>
     */
    public static function rules(): array
    {
        return [
            'bail',
            'required',
            'string',
            Password::min(8),
            function (string $attribute, string $value, Closure $fail): void {
                if (strlen($value) > 72) {
                    $fail('The password must be at most 72 bytes.');
                }

                if (str_contains($value, "\0")) {
                    $fail('The password must not contain null characters.');
                }
            },
        ];
    }
}
