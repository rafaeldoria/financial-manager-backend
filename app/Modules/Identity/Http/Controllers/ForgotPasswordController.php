<?php

namespace App\Modules\Identity\Http\Controllers;

use Illuminate\Contracts\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Password;
use Throwable;

final class ForgotPasswordController
{
    public function __invoke(Request $request): JsonResponse
    {
        $email = mb_strtolower($request->validate(['email' => ['required', 'string', 'email', 'max:254']])['email']);

        try {
            // Only a verified address receives the link, and the answer never says whether one was sent.
            Password::sendResetLink([
                'email' => $email,
                'email_verified_at' => static fn (Builder $query) => $query->whereNotNull('email_verified_at'),
            ]);
        } catch (Throwable $exception) {
            Log::error('Password reset email could not be sent.', ['exception' => $exception::class]);
        }

        return response()->json(['message' => 'If the address belongs to a verified account, a reset link is on its way.']);
    }
}
