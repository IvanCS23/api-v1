<?php

namespace App\Providers;

use App\Services\Payments\PaymentService;
use App\Support\Subscriptions\MercadoPagoTestPayer;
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

    public function boot(): void
    {
        // El comprador de prueba del sandbox nunca debe llegar a producción.
        MercadoPagoTestPayer::assertAllowedIn((string) $this->app->environment());
    }
}
