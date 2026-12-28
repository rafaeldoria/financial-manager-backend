<?php

namespace App\Modules\Identity\Http\Controllers;

use App\Modules\Identity\Http\Requests\UpdateProfileRequest;
use App\Modules\Identity\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** The signed-in user's own profile. No route takes a user identifier. */
final class ProfileController
{
    public function show(Request $request): JsonResponse
    {
        return $this->profile($request->user());
    }

    public function update(UpdateProfileRequest $request): JsonResponse
    {
        $user = $request->user();
        $user->fill($request->validated())->save();

        return $this->profile($user);
    }

    private function profile(User $user): JsonResponse
    {
        return response()->json(['data' => [
            'email' => $user->email,
            'full_name' => $user->full_name,
            'sex' => $user->sex,
            'birth_date' => $user->birth_date,
            'city' => $user->city,
            'state' => $user->state,
        ]]);
    }
}
