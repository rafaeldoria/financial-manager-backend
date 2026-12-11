<?php

namespace App\Modules\Identity\Http\Controllers;

use App\Modules\Identity\Models\User;
use Illuminate\Auth\Events\Verified;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

final class VerifyEmailController
{
    public function __invoke(Request $request, string $id, string $hash): RedirectResponse
    {
        $origin = rtrim((string) config('app.url'), '/');
        $user = $request->hasValidRelativeSignature() ? User::query()->find($id) : null;

        // Every failure looks the same, so the link never reveals whether an account exists.
        if (! $user || ! hash_equals(sha1($user->getEmailForVerification()), $hash)) {
            return redirect($origin.'/verify-email?status=invalid');
        }

        if (! $user->hasVerifiedEmail()) {
            $user->markEmailAsVerified();
            event(new Verified($user));
        }

        return redirect($origin.'/verify-email?status=verified');
    }
}
