<?php

namespace App\Services\Payments\Extractors;

use App\Services\Payments\Contracts\PaymentDetailsExtractor;
use App\Services\Payments\Data\PaymentDetails;
use Illuminate\Support\Arr;

/**
 * Tarjeta: titular, últimos 4 dígitos (enmascarados) y código de autorización.
 * Nunca se guardan first_six_digits ni datos completos de la tarjeta.
 */
class CardDetailsExtractor implements PaymentDetailsExtractor
{
    public function extract(array $mpPayment): PaymentDetails
    {
        $lastFour = Arr::get($mpPayment, 'card.last_four_digits');
        $lastFour = is_string($lastFour) && preg_match('/^\d{4}$/', $lastFour) ? $lastFour : null;

        $name = Arr::get($mpPayment, 'card.cardholder.name');

        return new PaymentDetails(
            authorizationCode: self::limit(Arr::get($mpPayment, 'authorization_code'), 50),
            cardName: self::limit($name, 255),
            cardNumbers: $lastFour ? '**** '.$lastFour : null,
        );
    }

    protected static function limit(mixed $value, int $max): ?string
    {
        return is_scalar($value) && (string) $value !== '' ? mb_substr((string) $value, 0, $max) : null;
    }
}
