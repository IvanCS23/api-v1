<?php

namespace App\Services\Payments\Factories;

use App\Enums\PaymentTypeKey;
use App\Services\Payments\Checkout\ExpiringTypeConfigurator;
use App\Services\Payments\Contracts\CheckoutConfigurator;
use App\Services\Payments\Contracts\PaymentDetailsExtractor;
use App\Services\Payments\Contracts\PaymentMethodFactory;
use App\Services\Payments\Extractors\DeferredDetailsExtractor;

class BankTransferPaymentFactory implements PaymentMethodFactory
{
    public function key(): PaymentTypeKey
    {
        return PaymentTypeKey::BankTransfer;
    }

    public function createCheckoutConfigurator(): CheckoutConfigurator
    {
        // MP recomienda al menos 3 días de vigencia para pagos offline.
        return new ExpiringTypeConfigurator($this->key(), 72);
    }

    public function createDetailsExtractor(): PaymentDetailsExtractor
    {
        return new DeferredDetailsExtractor;
    }
}
