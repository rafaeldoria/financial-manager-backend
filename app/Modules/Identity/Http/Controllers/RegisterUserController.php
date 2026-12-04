<?php

namespace App\Modules\Identity\Http\Controllers;

use App\Modules\Identity\Actions\RegisterUser;
use App\Modules\Identity\Http\Requests\RegisterUserRequest;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Response;
use Illuminate\Validation\ValidationException;
use RuntimeException;

final class RegisterUserController
{
    public function __invoke(RegisterUserRequest $request, RegisterUser $registerUser): Response
    {
        try {
            $registerUser->handle($request->validated('email'), $request->validated('password'));
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['email' => __('validation.unique', ['attribute' => 'email'])]);
        } catch (QueryException) {
            // Database exceptions can contain the email and password hash in their SQL bindings.
            throw new RuntimeException('Unable to persist a registered account.');
        }

        return response()->noContent(Response::HTTP_CREATED);
    }
}
