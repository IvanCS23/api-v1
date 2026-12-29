<?php

namespace App\Support\Subscriptions;

use App\Models\User;
use RuntimeException;

/**
 * Comprador de prueba del sandbox de Mercado Pago
 * (MERCADOPAGO_TEST_PAYER_EMAIL).
 *
 * Mercado Pago rechaza el pago ("Una de las partes con la que intentas hacer
 * el pago es de prueba") si el pagador que se le manda no es una cuenta de
 * prueba. Con APP_ENV=local o testing el checkout manda este correo en lugar
 * del del usuario de FacturaPro:
 * - Paquete (Checkout Pro): sin la variable no se manda `payer` y el
 *   comprador escribe su correo en Mercado Pago.
 * - Premium (preapproval): Mercado Pago exige `payer_email`; sin la variable
 *   el checkout responde 503 TEST_PAYER_MISSING.
 *
 * En cualquier otro ambiente se manda el correo del usuario, y la app no
 * arranca si la variable está definida (PaymentServiceProvider::boot()).
 */
final class MercadoPagoTestPayer
{
    /** @var list<string> */
    public const ALLOWED_ENVIRONMENTS = ['local', 'testing'];

    /** El correo configurado; vacío o sólo espacios cuenta como no definido. */
    public static function email(): ?string
    {
        $email = trim((string) config('services.mercadopago.test_payer_email'));

        return $email === '' ? null : $email;
    }

    public static function appliesIn(string $environment): bool
    {
        return in_array($environment, self::ALLOWED_ENVIRONMENTS, true);
    }

    /**
     * Correo del pagador para el checkout. null: no hay que mandar pagador
     * (sólo pasa en local o testing sin la variable).
     */
    public static function payerEmailFor(User $user, string $environment): ?string
    {
        return self::appliesIn($environment) ? self::email() : $user->email;
    }

    /** Lo llama PaymentServiceProvider::boot(): falla al arrancar fuera de local/testing. */
    public static function assertAllowedIn(string $environment): void
    {
        if (self::email() !== null && ! self::appliesIn($environment)) {
            throw new RuntimeException(sprintf(
                'MERCADOPAGO_TEST_PAYER_EMAIL sólo se permite con APP_ENV=local o testing (APP_ENV=%s). '
                .'Bórrala del .env (o déjala vacía) y vuelve a cachear la configuración: con ella los cobros irían a nombre del comprador de prueba del sandbox.',
                $environment,
            ));
        }
    }
}
