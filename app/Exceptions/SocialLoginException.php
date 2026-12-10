<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * El login social no puede continuar. `$reason` es un código estable: el
 * callback lo manda al frontend (?error=...) solo si está en
 * FRONTEND_ERRORS; cualquier otro motivo sale como provider_error. Next.js
 * muestra su propio mensaje por código, nunca texto del proveedor.
 */
class SocialLoginException extends RuntimeException
{
    /** Únicos valores de ?error= que recibe el frontend. */
    public const FRONTEND_ERRORS = [
        'not_client',
        'account_not_found',
        'email_not_verified',
        'user_inactive',
        'provider_error',
        'account_conflict',
    ];

    public function __construct(public readonly string $reason)
    {
        parent::__construct(self::messageFor($reason));
    }

    public static function frontendCode(string $reason): string
    {
        return in_array($reason, self::FRONTEND_ERRORS, true) ? $reason : 'provider_error';
    }

    public static function messageFor(string $reason): string
    {
        return match ($reason) {
            'account_not_found' => 'No existe una cuenta de FacturaPro con ese correo. Pide a un administrador que te dé de alta.',
            'not_client' => 'El inicio de sesión con Google o Microsoft solo está disponible para cuentas de cliente.',
            'user_inactive' => 'Esta cuenta se encuentra desactivada. Contacta a un administrador.',
            'email_not_verified' => 'El proveedor no confirmó que ese correo te pertenece.',
            'account_conflict' => 'Tu usuario ya está vinculado a otra cuenta de este proveedor.',
            'invalid_code' => 'El código de inicio de sesión no es válido o ya expiró.',
            'invalid_signup_token' => 'Tu sesión de registro venció o ya se usó. Vuelve a intentarlo con Google o Microsoft.',
            default => 'No se pudo iniciar sesión con el proveedor. Inténtalo de nuevo.',
        };
    }
}
