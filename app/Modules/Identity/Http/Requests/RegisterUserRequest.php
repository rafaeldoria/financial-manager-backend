<?php

namespace App\Modules\Identity\Http\Requests;

use App\Modules\Identity\Rules\PasswordPolicy;
use Illuminate\Foundation\Http\FormRequest;

final class RegisterUserRequest extends FormRequest
{
    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'email' => ['bail', 'required', 'string', 'email', 'max:254'],
            'password' => PasswordPolicy::rules(),
        ];
    }
}
