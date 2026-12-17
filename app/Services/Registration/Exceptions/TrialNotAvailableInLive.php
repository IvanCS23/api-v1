<?php

namespace App\Services\Registration\Exceptions;

use RuntimeException;

/** Registro de clientes: la prueba sólo se gasta en Test y la empresa ya no opera ahí. */
final class TrialNotAvailableInLive extends RuntimeException
{
    public function __construct(public readonly int $companyId)
    {
        parent::__construct("La empresa {$companyId} opera en Live: la prueba sólo se usa en Test.");
    }
}
