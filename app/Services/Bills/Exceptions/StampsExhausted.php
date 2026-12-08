<?php

namespace App\Services\Bills\Exceptions;

use App\Services\Bills\Data\StampBalance;

class StampsExhausted extends BillingBlocked
{
    public function __construct(StampBalance $balance)
    {
        parent::__construct($balance, 'Se terminaron las facturas de tu paquete.');
    }

    public function errorCode(): string
    {
        return 'stamps_exhausted';
    }
}
