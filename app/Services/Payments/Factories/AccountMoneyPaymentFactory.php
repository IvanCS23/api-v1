<?php

namespace App\Services\Payments\Factories;

use App\Enums\PaymentTypeKey;
use App\Services\Payments\Checkout\RestrictedTypeConfigurator;
use App\Services\Payments\Contracts\CheckoutConfigurator;
use App\Services\Payments\Contracts\PaymentDetailsExtractor;
use App\Services\Payments\Contracts\PaymentMethodFactory;
use App\Services\Payments\Extractors\WalletDetailsExtractor;

class AccountMoneyPaymentFactory implements PaymentMethodFactory
{
    public function key(): PaymentTypeKey
    {
        return PaymentTypeKey::AccountMoney;
    }

    public function createCheckoutConfigurator(): CheckoutConfigurator
    {
        return new RestrictedTypeConfigurator($this->key());
    }

    public function createDetailsExtractor(): PaymentDetailsExtractor
    {
        return new WalletDetailsExtractor;
    }
}
