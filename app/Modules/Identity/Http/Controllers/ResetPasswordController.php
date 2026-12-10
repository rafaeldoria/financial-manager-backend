<?php

namespace App\Modules\Identity\Http\Controllers;

use App\Modules\Identity\Http\Requests\ResetPasswordRequest;
use App\Modules\Identity\Models\User;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Contracts\Database\Eloquent\Builder;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Password;
use Illuminate\Validation\ValidationException;

final class ResetPasswordController
{
    public function __invoke(ResetPasswordRequest $request): Response
    {
        $status = Password::reset(
            [
                'email' => mb_strtolower($request->validated('email')),
                'token' => $request->validated('token'),
                'password' => $request->validated('password'),
                'email_verified_at' => static fn (Builder $query) => $query->whereNotNull('email_verified_at'),
            ],
            function (User $user, string $password): void {
                $user->forceFill(['password' => $password])->save();

                event(new PasswordReset($user));
            },
        );

        // An unknown address, an unverified one, and a wrong, expired, or used token all fail the same way.
        if ($status !== Password::PASSWORD_RESET) {
            throw ValidationException::withMessages(['email' => 'This password reset link is invalid or has expired.']);
        }

        return response()->noContent();
    }
}
