<?php

namespace App\Services\Bills\Exceptions;

use App\Services\Bills\Data\StampBalance;
use RuntimeException;

/**
 * Base de los bloqueos de facturación. El controlador la convierte en 403
 * con { code, message, stamp_balance }.
 */
abstract class BillingBlocked extends RuntimeException
{
    public function __construct(public readonly StampBalance $balance, string $message)
    {
        parent::__construct($message);
    }

    abstract public function errorCode(): string;
}
