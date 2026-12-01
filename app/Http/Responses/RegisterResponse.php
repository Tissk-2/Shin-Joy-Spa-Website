<?php

namespace App\Http\Responses;

use App\Support\SafeIntendedPath;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Http\JsonResponse;
use Laravel\Fortify\Contracts\RegisterResponse as RegisterResponseContract;
use Laravel\Fortify\Fortify;
use Symfony\Component\HttpFoundation\Response;

class RegisterResponse implements RegisterResponseContract
{
    public function toResponse($request): Response
    {
        if ($request->wantsJson()) {
            return new JsonResponse('', 201);
        }

        $user = $request->user();

        if ($user instanceof MustVerifyEmail && ! $user->hasVerifiedEmail()) {
            SafeIntendedPath::retainForUser($request, $user);

            return redirect()->route('verification.notice');
        }

        return redirect(SafeIntendedPath::pullForUser($request, $user) ?? Fortify::redirects('register'));
    }
}
