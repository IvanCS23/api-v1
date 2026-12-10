<?php

namespace App\Services\Registration\Exceptions;

use RuntimeException;

/** Registro de clientes: la empresa ya recibió su paquete de prueba. */
final class TrialAlreadyGranted extends RuntimeException
{
    public function __construct(public readonly int $companyId)
    {
        parent::__construct("La empresa {$companyId} ya recibió su paquete de prueba.");
    }
}
