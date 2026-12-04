<?php

namespace App\Services\Payments\Factories;

use App\Enums\PaymentTypeKey;
use App\Services\Payments\Checkout\RestrictedTypeConfigurator;
use App\Services\Payments\Contracts\CheckoutConfigurator;
use App\Services\Payments\Contracts\PaymentDetailsExtractor;
use App\Services\Payments\Contracts\PaymentMethodFactory;
use App\Services\Payments\Extractors\CardDetailsExtractor;

class DebitCardPaymentFactory implements PaymentMethodFactory
{
    public function key(): PaymentTypeKey
    {
        return PaymentTypeKey::DebitCard;
    }

    public function createCheckoutConfigurator(): CheckoutConfigurator
    {
        // Débito: sin mensualidades.
        return new RestrictedTypeConfigurator($this->key(), 1);
    }

    public function createDetailsExtractor(): PaymentDetailsExtractor
    {
        return new CardDetailsExtractor;
    }
}
