<?php

namespace App\Modules\Identity\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;
use Throwable;

final class ResendVerificationController
{
    public function __invoke(Request $request): JsonResponse|Response
    {
        $user = $request->user();

        if ($user->hasVerifiedEmail()) {
            return response()->noContent();
        }

        try {
            $user->sendEmailVerificationNotification();
        } catch (Throwable $exception) {
            Log::error('Verification email could not be sent.', ['user_id' => $user->getKey(), 'exception' => $exception::class]);

            return response()->json(['message' => 'We could not send the email. Try again later.'], Response::HTTP_SERVICE_UNAVAILABLE);
        }

        return response()->noContent();
    }
}
