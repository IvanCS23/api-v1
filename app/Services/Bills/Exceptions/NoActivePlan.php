<?php

namespace App\Services\Bills\Exceptions;

use App\Services\Bills\Data\StampBalance;

class NoActivePlan extends BillingBlocked
{
    public function __construct(StampBalance $balance)
    {
        parent::__construct($balance, 'No tienes un paquete o suscripción vigente para facturar.');
    }

    public function errorCode(): string
    {
        return 'no_active_plan';
    }
}
