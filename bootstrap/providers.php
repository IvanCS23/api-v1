<?php

use App\Providers\AppServiceProvider;
use App\Providers\BillingServiceProvider;
use App\Providers\PaymentServiceProvider;

return [
    AppServiceProvider::class,
    BillingServiceProvider::class,
    PaymentServiceProvider::class,
];
