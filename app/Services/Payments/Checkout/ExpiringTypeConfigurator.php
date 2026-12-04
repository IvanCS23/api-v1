<?php

namespace App\Services\Payments\Checkout;

use App\Enums\PaymentTypeKey;

/**
 * Para pagos diferidos (OXXO, SPEI): además de restringir el tipo,
 * fija la vigencia del comprobante para que no quede una orden abierta indefinidamente.
 */
class ExpiringTypeConfigurator extends RestrictedTypeConfigurator
{
    public function __construct(PaymentTypeKey $allowed, protected int $expiresInHours = 72)
    {
        parent::__construct($allowed);
    }

    public function configure(array $preference): array
    {
        $preference = parent::configure($preference);
        // Formato de MP: yyyy-MM-dd'T'HH:mm:ss.SSSz, p. ej. 2026-12-05T23:59:59.000-06:00
        $preference['date_of_expiration'] = now()->addHours($this->expiresInHours)->format('Y-m-d\TH:i:s.vP');

        return $preference;
    }
}
