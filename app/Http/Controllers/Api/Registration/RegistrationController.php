<?php

namespace App\Http\Controllers\Api\Registration;

use App\Enums\AuditAction;
use App\Http\Controllers\Controller;
use App\Http\Requests\Registration\RegisterRequest;
use App\Http\Resources\UserResource;
use App\Services\AuditLogger;
use App\Services\Auth\ApiTokenIssuer;
use App\Services\Registration\EmailVerificationService;
use App\Services\Registration\Exceptions\EmailAlreadyRegistered;
use App\Services\Registration\SelfRegistrationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Validation\ValidationException;

/**
 * Registro de clientes con correo — POST /api/register.
 *
 * Crea empresa + usuario client sin verificar + prueba
 * (SelfRegistrationService), manda el enlace de verificación en cola y
 * devuelve el token de sesión igual que POST /api/login.
 */
class RegistrationController extends Controller
{
    public function __construct(
        private readonly SelfRegistrationService $registration,
        private readonly EmailVerificationService $verification,
        private readonly ApiTokenIssuer $tokens,
    ) {}

    public function register(RegisterRequest $request): JsonResponse
    {
        $data = $request->validated();

        try {
            $user = $this->registration->register($data, $data['password'], emailVerified: false);
        } catch (EmailAlreadyRegistered $e) {
            throw ValidationException::withMessages(['email' => [$e->getMessage()]]);
        }

        AuditLogger::record($user, AuditAction::UserSelfRegistered, $request, ['source' => 'email'], $user);
        $this->verification->send($user);

        return response()->json([
            'token' => $this->tokens->issue($user, $request->ip()),
            'user' => new UserResource($user->load('company')),
        ], 201);
    }
}
