<?php

namespace App\Services\Library\Exceptions;

use RuntimeException;

/** 403 LIBRARY_PAID_LOCKED: recurso de paga sin plan comprado vigente. */
class PaidResourceLocked extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('Este recurso es de paga. Contrata un paquete o la suscripción para verlo.');
    }

    public function errorCode(): string
    {
        return 'LIBRARY_PAID_LOCKED';
    }
}
