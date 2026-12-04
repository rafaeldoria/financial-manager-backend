<?php

namespace App\Modules\Identity\Http\Requests;

use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rules\Password;

final class RegisterUserRequest extends FormRequest
{
    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'email' => ['bail', 'required', 'string', 'email', 'max:254'],
            'password' => [
                'bail',
                'required',
                'string',
                Password::min(15),
                function (string $attribute, string $value, Closure $fail): void {
                    if (strlen($value) > 72) {
                        $fail('The password must be at most 72 bytes.');
                    }

                    if (str_contains($value, "\0")) {
                        $fail('The password must not contain null characters.');
                    }
                },
            ],
        ];
    }
}
