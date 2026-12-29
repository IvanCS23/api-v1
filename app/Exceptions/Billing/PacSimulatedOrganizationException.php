<?php

namespace App\Exceptions\Billing;

/**
 * La empresa opera con una organización simulada (BILLING_SIMULATE_PAC_SETUP,
 * id "sim_…"): ninguna operación llega a Facturapi.
 *
 * Se lanza antes de cualquier HTTP, igual que una configuración inválida,
 * así que hereda su clasificación de fallo definitivo. La API responde
 * 409 PAC_SIMULATED_ORGANIZATION con el mensaje de la excepción (MESSAGE o
 * uno propio de FACTURAPI_SIMULATE; nunca texto del PAC).
 */
final class PacSimulatedOrganizationException extends PacConfigurationException
{
    public const REASON = 'pac_organization_simulated';

    public const CODE = 'PAC_SIMULATED_ORGANIZATION';

    public const MESSAGE = 'Esta empresa usa una organización simulada; no se puede timbrar.';

    public function __construct(string $message = self::MESSAGE)
    {
        parent::__construct(self::REASON, $message);
    }
}
