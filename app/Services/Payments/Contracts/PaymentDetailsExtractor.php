<?php

namespace App\Services\Payments\Contracts;

use App\Services\Payments\Data\PaymentDetails;

/**
 * Producto B: extrae de la respuesta de /v1/payments de Mercado Pago
 * los datos específicos del método (tarjeta, referencia, vencimiento).
 */
interface PaymentDetailsExtractor
{
    /**
     * @param  array<string, mixed>  $mpPayment
     */
    public function extract(array $mpPayment): PaymentDetails;
}
