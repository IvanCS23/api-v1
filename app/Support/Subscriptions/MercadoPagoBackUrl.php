<?php

namespace App\Support\Subscriptions;

/**
 * Revisa MERCADOPAGO_BACK_URL antes de crear un preapproval (Premium).
 *
 * Mercado Pago responde 400 "Invalid value for back_url, must be a valid URL"
 * si la URL no es https pública: así fallaron en local las órdenes 15, 16,
 * 17 y 20 con http://localhost:3000. Checkout Pro (paquetes) sí la acepta,
 * sin auto_return (PackagePurchaseService::autoReturn()).
 */
final class MercadoPagoBackUrl
{
    /** Hosts que Mercado Pago nunca acepta: no son públicos. */
    private const LOCAL_HOSTS = ['localhost', '0.0.0.0', '::1', '[::1]'];

    /**
     * Qué impide usarla en un preapproval, o null si sirve.
     */
    public static function subscriptionProblem(?string $url): ?string
    {
        $url = trim((string) $url);

        if ($url === '') {
            return 'missing';
        }

        $parts = parse_url($url);

        if (! is_array($parts) || ! isset($parts['scheme'], $parts['host']) || filter_var($url, FILTER_VALIDATE_URL) === false) {
            return 'not_a_url';
        }

        if (strtolower($parts['scheme']) !== 'https') {
            return 'not_https';
        }

        return self::isLocalHost(strtolower($parts['host'])) ? 'not_public' : null;
    }

    private static function isLocalHost(string $host): bool
    {
        if (in_array($host, self::LOCAL_HOSTS, true) || str_ends_with($host, '.localhost')) {
            return true;
        }

        $ip = trim($host, '[]');

        // Loopback, privadas y reservadas (127.0.0.1, 10.x, 192.168.x…).
        return filter_var($ip, FILTER_VALIDATE_IP) !== false
            && filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false;
    }
}
