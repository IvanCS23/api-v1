<?php

namespace App\Providers;

use App\Services\Payments\PaymentService;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\ServiceProvider;

class PaymentServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(PaymentService::class, function (Application $app) {
            $factories = array_map(
                fn (string $class) => $app->make($class),
                (array) config('payments.methods', []),
            );

            return new PaymentService($factories);
        });
    }
}
