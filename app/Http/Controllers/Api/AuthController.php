<?php

namespace App\Http\Controllers\Api;

use App\Enums\LoginPortal;
use App\Enums\UserStatus;
use App\Http\Controllers\Controller;
use App\Http\Resources\UserResource;
use App\Models\User;
use App\Services\Auth\ApiTokenIssuer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class AuthController extends Controller
{
    public function __construct(private readonly ApiTokenIssuer $tokens) {}

    /**
     * Authenticate the user and return an API token.
     *
     * Con la contraseña correcta en un portal que no es el de su rol, la
     * respuesta es la de credenciales incorrectas. attemptWhen revisa el
     * portal antes de iniciar sesión: no toca al usuario (ni re-hashea su
     * contraseña) y tarda lo mismo que una contraseña incorrecta.
     */
    public function login(Request $request): JsonResponse
    {
        $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required', 'string'],
            'portal' => ['required', Rule::enum(LoginPortal::class)],
        ]);

        $portal = LoginPortal::from($request->input('portal'));

        if (! Auth::guard('web')->attemptWhen(
            $request->only('email', 'password'),
            fn (User $user): bool => $this->belongsToPortal($user, $portal),
        )) {
            throw ValidationException::withMessages([
                'email' => [LoginPortal::INVALID_CREDENTIALS_MESSAGE],
            ]);
        }

        /** @var User $user */
        $user = Auth::guard('web')->user();

        if ($user->status !== UserStatus::Active) {
            Auth::guard('web')->logout();

            throw ValidationException::withMessages([
                'email' => ['Esta cuenta se encuentra desactivada. Contacta a un administrador.'],
            ]);
        }

        $plainToken = $this->tokens->issue($user, $request->ip());

        return response()->json([
            'token' => $plainToken,
            'user' => new UserResource($user->load('company')),
        ]);
    }

    /**
     * Return the authenticated user.
     */
    public function user(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user('api');

        return response()->json(['user' => new UserResource($user->load('company'))]);
    }

    /**
     * Revoke the user's API token.
     */
    public function logout(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user('api');
        $user->forceFill(['api_token' => null])->save();

        return response()->json(['message' => 'Sesión cerrada correctamente.']);
    }

    /** El motivo real sólo queda en el log, sin correo ni contraseña. */
    private function belongsToPortal(User $user, LoginPortal $portal): bool
    {
        if ($portal->allows($user->role)) {
            return true;
        }

        Log::warning('auth.portal_mismatch', ['user_id' => $user->id, 'portal' => $portal->value]);

        return false;
    }
}
