<?php

namespace App\Support\Registration;

use App\Models\Company;

/**
 * Registro de clientes: nombre fijo y único con el que el alta automática
 * crea la organización (POST /organizations): nombre comercial + los
 * primeros 8 caracteres del uuid de la empresa. Así, tras una respuesta
 * ambigua, la búsqueda por nombre encuentra sólo la de esta empresa.
 *
 * Ese nombre NO es el visible: en el mismo job, antes de quedar ready (y de
 * poder emitir), PUT /legal fija legal.name = nombre comercial, que es lo que
 * Facturapi muestra en el PDF y en los correos.
 */
final class OrganizationName
{
    private const MAX_LENGTH = 100;

    public static function for(Company $company): string
    {
        $suffix = substr(str_replace('-', '', (string) $company->uuid), 0, 8);
        $base = trim((string) ($company->trade_name ?: $company->legal_name ?: 'Empresa'));

        return mb_substr($base, 0, self::MAX_LENGTH - mb_strlen($suffix) - 1).' '.$suffix;
    }
}
