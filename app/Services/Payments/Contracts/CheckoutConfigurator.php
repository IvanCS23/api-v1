<?php

namespace App\Services\Payments\Contracts;

/**
 * Producto A: ajusta el payload de una preferencia de Checkout Pro
 * para ofrecer solo este método de pago.
 */
interface CheckoutConfigurator
{
    /**
     * @param  array<string, mixed>  $preference
     * @return array<string, mixed>
     */
    public function configure(array $preference): array;
}
