<?php

namespace App\Services\Billing\Exceptions;

use RuntimeException;

/** La llave Test obtenida pertenece a otra organización: no se guarda. */
final class TestKeyOwnerMismatch extends RuntimeException
{
    public function __construct(public readonly string $ownerId)
    {
        parent::__construct("La llave Test pertenece a la organización {$ownerId}.");
    }
}
