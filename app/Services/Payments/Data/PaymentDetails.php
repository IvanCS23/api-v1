<?php

namespace App\Services\Payments\Data;

use Carbon\CarbonImmutable;

final readonly class PaymentDetails
{
    public function __construct(
        public ?string $authorizationCode = null,
        public ?string $cardName = null,
        public ?string $cardNumbers = null,
        public ?CarbonImmutable $expireDate = null,
    ) {}
}
