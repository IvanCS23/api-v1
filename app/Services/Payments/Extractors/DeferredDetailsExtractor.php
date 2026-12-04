<?php

namespace App\Services\Payments\Extractors;

use App\Services\Payments\Contracts\PaymentDetailsExtractor;
use App\Services\Payments\Data\PaymentDetails;
use Carbon\CarbonImmutable;
use Illuminate\Support\Arr;

/**
 * Pagos diferidos (OXXO, SPEI): la referencia de pago se guarda como
 * authorization_code y la fecha límite como expire_date.
 */
class DeferredDetailsExtractor implements PaymentDetailsExtractor
{
    public function extract(array $mpPayment): PaymentDetails
    {
        $reference = Arr::get($mpPayment, 'transaction_details.payment_method_reference_id')
            ?? Arr::get($mpPayment, 'authorization_code');

        $expires = Arr::get($mpPayment, 'date_of_expiration');

        return new PaymentDetails(
            authorizationCode: is_scalar($reference) && $reference !== '' ? mb_substr((string) $reference, 0, 50) : null,
            expireDate: is_string($expires) && $expires !== '' ? CarbonImmutable::parse($expires) : null,
        );
    }
}
