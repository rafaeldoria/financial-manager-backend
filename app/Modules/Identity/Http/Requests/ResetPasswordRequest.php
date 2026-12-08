<?php

namespace App\Modules\Identity\Http\Requests;

use App\Modules\Identity\Rules\PasswordPolicy;
use Illuminate\Foundation\Http\FormRequest;

final class ResetPasswordRequest extends FormRequest
{
    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'token' => ['required', 'string', 'max:255'],
            'email' => ['bail', 'required', 'string', 'email', 'max:254'],
            'password' => PasswordPolicy::rules(),
        ];
    }
}
