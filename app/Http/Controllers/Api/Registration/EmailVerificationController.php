<?php

namespace App\Http\Controllers\Api\Registration;

use App\Enums\AuditAction;
use App\Http\Controllers\Controller;
use App\Services\AuditLogger;
use App\Services\Registration\EmailVerificationService;
use App\Services\Registration\OrganizationProvisioningDispatcher;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Registro de clientes — Verificación del correo.
 *
 * POST /api/email/verify                     (sin sesión) token del enlace
 * POST /api/email/verification-notification  (con sesión) reenviar el enlace
 *
 * Al verificar, si la empresa ya tiene sus datos fiscales y su alta en
 * Facturapi está pendiente, se encola la creación de la organización.
 */
class EmailVerificationController extends Controller
{
    public const INVALID_CODE = 'EMAIL_VERIFICATION_INVALID';

    public const INVALID_MESSAGE = 'El enlace de verificación no es válido o ya venció. Pide uno nuevo desde tu cuenta.';

    public function __construct(private readonly EmailVerificationService $verification) {}

    public function verify(Request $request, OrganizationProvisioningDispatcher $provisioning): JsonResponse
    {
        $data = $request->validate(['token' => ['required', 'string', 'max:128']]);

        $user = $this->verification->verify($data['token']);

        if ($user === null) {
            return response()->json(['code' => self::INVALID_CODE, 'message' => self::INVALID_MESSAGE], 422);
        }

        AuditLogger::record($user, AuditAction::EmailVerified, $request, [], $user);
        $provisioning->dispatchIfReady($user->company);

        return response()->json(['verified' => true, 'message' => 'Tu correo quedó verificado.']);
    }

    public function resend(Request $request): JsonResponse
    {
        $user = $request->user('api');

        if ($user->email_verified_at !== null) {
            return response()->json(['already_verified' => true, 'message' => 'Tu correo ya está verificado.']);
        }

        $this->verification->send($user);

        return response()->json([
            'already_verified' => false,
            'message' => 'Te enviamos un nuevo enlace de verificación. Revisa tu bandeja de entrada.',
        ], 202);
    }
}
