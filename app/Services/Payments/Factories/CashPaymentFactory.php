<?php

namespace App\Services\Payments\Factories;

use App\Enums\PaymentTypeKey;
use App\Services\Payments\Checkout\ExpiringTypeConfigurator;
use App\Services\Payments\Contracts\CheckoutConfigurator;
use App\Services\Payments\Contracts\PaymentDetailsExtractor;
use App\Services\Payments\Contracts\PaymentMethodFactory;
use App\Services\Payments\Extractors\DeferredDetailsExtractor;

class CashPaymentFactory implements PaymentMethodFactory
{
    public function key(): PaymentTypeKey
    {
        return PaymentTypeKey::Cash;
    }

    public function createCheckoutConfigurator(): CheckoutConfigurator
    {
        return new ExpiringTypeConfigurator($this->key(), 72);
    }

    public function createDetailsExtractor(): PaymentDetailsExtractor
    {
        return new DeferredDetailsExtractor;
    }
}
