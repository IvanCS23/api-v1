<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * Regla de contratación incumplida. `$reason` es un código estable para el
 * frontend; el controlador lo traduce a HTTP con status().
 */
class BillingException extends RuntimeException
{
    public function __construct(public readonly string $reason)
    {
        parent::__construct(self::messageFor($reason).self::localHint($reason));
    }

    /** En desarrollo local, qué variable del .env falta (nunca su valor). */
    private static function localHint(string $reason): string
    {
        if (! app()->environment('local')) {
            return '';
        }

        return match ($reason) {
            'back_url_invalid' => ' Pon en MERCADOPAGO_BACK_URL una URL https pública (un túnel al frontend); Mercado Pago no acepta localhost.',
            'test_payer_missing' => ' Pon en MERCADOPAGO_TEST_PAYER_EMAIL el correo de tu comprador de prueba.',
            default => '',
        };
    }

    public static function messageFor(string $reason): string
    {
        return match ($reason) {
            'role_not_allowed' => 'Solo las cuentas de cliente pueden contratar paquetes y suscripciones.',
            'account_inactive' => 'Esta cuenta se encuentra desactivada. Contacta a un administrador.',
            'package_not_available' => 'El paquete no está disponible.',
            'subscription_exists' => 'Tu empresa ya tiene una suscripción anual activa.',
            'subscription_pending' => 'Alguien de tu empresa ya está contratando la suscripción anual. Espera a que Mercado Pago confirme el pago.',
            'subscription_not_found' => 'Tu empresa no tiene una suscripción anual activa.',
            'auto_renew_deadline_passed' => 'La renovación automática solo se puede desactivar con al menos 7 días de anticipación al vencimiento.',
            'insufficient_stamps' => 'No tienes timbres disponibles. Contrata un paquete o la suscripción anual.',
            'payment_provider_unavailable' => 'El cobro con Mercado Pago no está configurado.',
            'back_url_invalid' => 'La suscripción anual no está disponible por ahora: la dirección de regreso de Mercado Pago no está bien configurada.',
            'test_payer_missing' => 'La suscripción anual no está disponible en este entorno de pruebas: falta el comprador de prueba de Mercado Pago.',
            'order_not_found' => 'La orden no existe.',
            default => 'No se pudo comunicar con Mercado Pago. Inténtalo de nuevo.',
        };
    }

    public function status(): int
    {
        return match ($this->reason) {
            'role_not_allowed', 'account_inactive' => 403,
            'subscription_not_found', 'order_not_found' => 404,
            'subscription_exists', 'subscription_pending' => 409,
            'payment_provider_unavailable', 'payment_provider_error', 'back_url_invalid', 'test_payer_missing' => 503,
            default => 422,
        };
    }
}
