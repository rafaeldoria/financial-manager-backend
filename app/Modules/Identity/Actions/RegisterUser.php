<?php

namespace App\Modules\Identity\Actions;

use App\Modules\Identity\Models\User;
use SensitiveParameter;

final class RegisterUser
{
    public function handle(string $email, #[SensitiveParameter] string $password): void
    {
        User::query()->create([
            'email' => $email,
            'password' => $password,
        ]);
    }
}
