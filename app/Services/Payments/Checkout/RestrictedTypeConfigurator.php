<?php

namespace App\Services\Payments\Checkout;

use App\Enums\PaymentTypeKey;
use App\Services\Payments\Contracts\CheckoutConfigurator;

/**
 * Excluye de la preferencia todos los tipos de pago de Mercado Pago salvo el permitido.
 */
class RestrictedTypeConfigurator implements CheckoutConfigurator
{
    public function __construct(
        protected PaymentTypeKey $allowed,
        protected int $installments = 1,
    ) {}

    public function configure(array $preference): array
    {
        $excluded = array_values(array_filter(
            PaymentTypeKey::mercadoPagoTypes(),
            fn (string $type) => $type !== $this->allowed->value,
        ));

        $preference['payment_methods'] = array_merge($preference['payment_methods'] ?? [], [
            'excluded_payment_types' => array_map(fn (string $id) => ['id' => $id], $excluded),
            'installments' => max(1, $this->installments),
        ]);

        return $preference;
    }
}
