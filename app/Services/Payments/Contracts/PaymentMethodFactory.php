<?php

namespace App\Services\Payments\Contracts;

use App\Enums\PaymentTypeKey;

/**
 * Abstract Factory: cada método de pago es una familia que produce
 * los objetos que necesita el flujo de pago con Mercado Pago:
 *  - CheckoutConfigurator: cómo se ofrece el método en la preferencia/checkout.
 *  - PaymentDetailsExtractor: cómo se registran los datos del pago confirmado.
 */
interface PaymentMethodFactory
{
    public function key(): PaymentTypeKey;

    public function createCheckoutConfigurator(): CheckoutConfigurator;

    public function createDetailsExtractor(): PaymentDetailsExtractor;
}
