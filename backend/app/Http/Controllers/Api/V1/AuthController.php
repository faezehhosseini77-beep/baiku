<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Auth\LoginRequest;
use App\Http\Requests\Api\V1\Auth\RegisterRequest;
use App\Http\Resources\UserResource;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

/**
 * Cookie-based sign-in for the site (Sanctum SPA, the "web" session guard).
 */
class AuthController extends Controller
{
    public function register(RegisterRequest $request): JsonResponse
    {
        $user = User::create($request->validated()); // always a customer: role is not fillable

        // login() already gives the session a new id and CSRF token (session fixation);
        // the explicit regenerate() follows the Laravel docs and keeps that visible here.
        Auth::guard('web')->login($user);
        $request->session()->regenerate();

        return (new UserResource($user))->response()->setStatusCode(201);
    }

    public function login(LoginRequest $request): UserResource
    {
        // attempt() is timeboxed, so an unknown email and a wrong password take the same time,
        // and both get the same message: the API never says which emails have an account.
        if (! Auth::guard('web')->attempt($request->credentials())) {
            throw ValidationException::withMessages([
                'email' => 'ایمیل یا کلمه عبور درست نیست.',
            ]);
        }

        $request->session()->regenerate(); // see register()

        return new UserResource(Auth::guard('web')->user());
    }

    public function logout(Request $request): Response
    {
        Auth::guard('web')->logout();
        $request->session()->invalidate(); // drop the session and its data
        $request->session()->regenerateToken(); // and the CSRF token that belonged to it

        return response()->noContent();
    }

    public function me(Request $request): UserResource
    {
        return new UserResource($request->user());
    }
}
