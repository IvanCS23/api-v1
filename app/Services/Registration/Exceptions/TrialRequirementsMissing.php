<?php

namespace App\Services\Registration\Exceptions;

use RuntimeException;

/** Registro de clientes: a la empresa le falta algo para activar su prueba. */
final class TrialRequirementsMissing extends RuntimeException
{
    /**
     * @param  non-empty-list<string>  $missing  Códigos de TrialPackageService::REQUIREMENT_*.
     */
    public function __construct(public readonly array $missing)
    {
        parent::__construct('Faltan requisitos para activar la prueba: '.implode(', ', $missing).'.');
    }
}
