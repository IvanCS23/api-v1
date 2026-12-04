<?php

namespace App\Services\Payments\Extractors;

use App\Services\Payments\Contracts\PaymentDetailsExtractor;
use App\Services\Payments\Data\PaymentDetails;
use Illuminate\Support\Arr;

/**
 * Saldo Mercado Pago: no hay tarjeta ni vencimiento, solo autorización si existe.
 */
class WalletDetailsExtractor implements PaymentDetailsExtractor
{
    public function extract(array $mpPayment): PaymentDetails
    {
        $code = Arr::get($mpPayment, 'authorization_code');

        return new PaymentDetails(
            authorizationCode: is_scalar($code) && $code !== '' ? mb_substr((string) $code, 0, 50) : null,
        );
    }
}
