<?php

namespace App\Modules\Identity\Actions;

use App\Modules\Identity\Models\User;
use Illuminate\Support\Facades\Log;
use SensitiveParameter;
use Throwable;

final class RegisterUser
{
    public function handle(string $email, #[SensitiveParameter] string $password): void
    {
        $user = User::query()->create([
            'email' => $email,
            'password' => $password,
        ]);

        // The account exists even when the email cannot be sent; the user can request the link again after signing in.
        try {
            $user->sendEmailVerificationNotification();
        } catch (Throwable $exception) {
            Log::error('Verification email could not be sent.', ['user_id' => $user->getKey(), 'exception' => $exception::class]);
        }
    }
}
