<?php

namespace App\Modules\Identity\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;

final class LoginController
{
    public function __invoke(Request $request): JsonResponse|Response
    {
        $credentials = $request->validate([
            'email' => ['required', 'string', 'email', 'max:254'],
            'password' => ['required', 'string'],
        ]);

        $credentials['email'] = mb_strtolower($credentials['email']);
        $password = $credentials['password'];

        $authenticated = strlen($password) <= 72
            && ! str_contains($password, "\0")
            && Auth::guard('web')->attempt($credentials);

        if (! $authenticated) {
            return response()->json(['message' => 'The email address or password is incorrect.'], Response::HTTP_UNAUTHORIZED);
        }

        $request->session()->regenerate();

        return response()->noContent();
    }
}
