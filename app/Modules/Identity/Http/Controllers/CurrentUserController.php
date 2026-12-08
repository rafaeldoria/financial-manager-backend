<?php

namespace App\Modules\Identity\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class CurrentUserController
{
    public function __invoke(Request $request): JsonResponse
    {
        return response()->json([
            'email' => $request->user()->email,
            'email_verified' => $request->user()->hasVerifiedEmail(),
        ])
            ->header('Cache-Control', 'no-store, private');
    }
}
