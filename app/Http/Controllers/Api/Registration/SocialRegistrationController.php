<?php

namespace App\Http\Controllers\Api\Registration;

use App\Enums\AuditAction;
use App\Exceptions\SocialLoginException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Registration\SocialRegisterRequest;
use App\Http\Resources\UserResource;
use App\Models\SocialAccount;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\Auth\ApiTokenIssuer;
use App\Services\Auth\SocialLoginService;
use App\Services\Registration\Exceptions\EmailAlreadyRegistered;
use App\Services\Registration\SelfRegistrationService;
use Illuminate\Http\JsonResponse;

/**
 * Registro de clientes con Google/Microsoft — POST /api/register/social.
 *
 * Gasta el ticket de registro (atado al code_verifier del navegador) y crea
 * empresa + usuario client con el correo ya verificado + vínculo en
 * social_accounts + prueba. La contraseña es una al azar que nadie conoce
 * (para entrar con contraseña: "¿Olvidó su contraseña?"). Devuelve el token
 * igual que POST /api/login.
 */
class SocialRegistrationController extends Controller
{
    public const TOKEN_INVALID_CODE = 'SIGNUP_TOKEN_INVALID';

    public const EMAIL_TAKEN_CODE = 'EMAIL_TAKEN';

    public function __construct(
        private readonly SocialLoginService $social,
        private readonly SelfRegistrationService $registration,
        private readonly ApiTokenIssuer $tokens,
    ) {}

    public function register(SocialRegisterRequest $request): JsonResponse
    {
        $data = $request->validated();

        try {
            $profile = $this->social->consumeSignupTicket($data['signup_token'], $data['code_verifier']);
        } catch (SocialLoginException $e) {
            return response()->json(['code' => self::TOKEN_INVALID_CODE, 'message' => $e->getMessage()], 422);
        }

        $linked = SocialAccount::query()
            ->where('provider', $profile->provider->value)
            ->where('provider_user_id', $profile->providerUserId)
            ->exists();

        if ($linked || User::withTrashed()->whereRaw('LOWER(email) = ?', [$profile->email])->exists()) {
            return $this->emailTaken();
        }

        try {
            $user = $this->registration->register(
                [
                    'first_name' => $data['first_name'],
                    'last_name' => $data['last_name'],
                    'email' => $profile->email,
                    'phone' => $data['phone'],
                ],
                null,
                emailVerified: true,
                within: function (User $user) use ($profile): void {
                    SocialAccount::query()->create([
                        'user_id' => $user->id,
                        'provider' => $profile->provider->value,
                        'provider_user_id' => $profile->providerUserId,
                        'email' => $profile->email,
                        'last_used_at' => now(),
                    ]);
                },
            );
        } catch (EmailAlreadyRegistered) {
            return $this->emailTaken();
        }

        AuditLogger::record($user, AuditAction::UserSelfRegistered, $request, [
            'source' => 'social',
            'provider' => $profile->provider->value,
        ], $user);

        return response()->json([
            'token' => $this->tokens->issue($user, $request->ip()),
            'user' => new UserResource($user->load('company')),
        ], 201);
    }

    private function emailTaken(): JsonResponse
    {
        return response()->json(['code' => self::EMAIL_TAKEN_CODE, 'message' => EmailAlreadyRegistered::MESSAGE], 409);
    }
}
