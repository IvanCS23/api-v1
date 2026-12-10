<?php

namespace App\Support\Registration;

use App\Enums\CompanyPacSetupStatus;
use App\Models\Company;

/**
 * Registro de clientes: estado del alta en Facturapi tal como lo ve la API.
 * Los códigos de error son fijos y seguros: nunca el texto crudo del PAC.
 */
final class PacSetupState
{
    /** Facturapi rechazó los datos fiscales (PUT /legal) o la creación. */
    public const REJECTED_DATA = 'facturapi_rejected_data';

    /** Facturapi no respondió o falló de su lado; se reintentó sin éxito. */
    public const UNAVAILABLE = 'facturapi_unavailable';

    /** La cuenta ya tiene más de una organización con el nombre único. */
    public const NAME_CONFLICT = 'organization_name_conflict';

    /** La llave Test no se pudo obtener o no pertenece a la organización. */
    public const TEST_KEY_UNAVAILABLE = 'test_key_unavailable';

    /** Cualquier otro fallo. */
    public const UNEXPECTED = 'unexpected_error';

    public const MESSAGES = [
        self::REJECTED_DATA => 'Facturapi rechazó los datos fiscales. Revísalos en Datos fiscales y vuelve a intentarlo.',
        self::UNAVAILABLE => 'No pudimos comunicarnos con el servicio de facturación. Vuelve a intentarlo en unos minutos.',
        self::NAME_CONFLICT => 'No pudimos crear tu organización de facturación. Contacta a soporte.',
        self::TEST_KEY_UNAVAILABLE => 'Tu organización se creó, pero falta terminar su configuración. Vuelve a intentarlo.',
        self::UNEXPECTED => 'No pudimos terminar el alta de facturación. Vuelve a intentarlo.',
    ];

    /** @return array{status: string, error_code: ?string, message: ?string, can_retry: bool}|null */
    public static function toArray(Company $company): ?array
    {
        $status = $company->pac_setup_status;

        if ($status === null) {
            return null;
        }

        $failed = $status === CompanyPacSetupStatus::Failed;
        $code = $failed ? ($company->pac_setup_error ?? self::UNEXPECTED) : null;

        return [
            'status' => $status->value,
            'error_code' => $code,
            'message' => $code === null ? null : (self::MESSAGES[$code] ?? self::MESSAGES[self::UNEXPECTED]),
            'can_retry' => $failed && $code !== self::NAME_CONFLICT,
        ];
    }
}
