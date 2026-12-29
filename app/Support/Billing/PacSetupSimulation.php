<?php

namespace App\Support\Billing;

use App\Exceptions\Billing\PacSimulatedOrganizationException;
use App\Models\Company;
use App\Models\FacturapiOrganization;
use RuntimeException;

/**
 * Los dos interruptores de simulación para desarrollo local:
 *
 * - FACTURAPI_SIMULATE: Facturapi completo simulado (alta, emisión,
 *   cancelación, archivos y pagos) con FacturapiSimulator, sin red ni llaves.
 *   Incluye el alta simulada.
 * - BILLING_SIMULATE_PAC_SETUP: sólo el alta, sin User Key; toda operación
 *   que llamaría a Facturapi se rechaza.
 *
 * - La organización simulada se reconoce por su id ("sim_" + uuid de la
 *   empresa); los de Facturapi son ObjectId de 24 caracteres hexadecimales.
 * - Su llave Test es de relleno y nunca se envía: sin FACTURAPI_SIMULATE,
 *   PacCredentialGuard y FacturapiOrganizationClient rechazan el id antes de
 *   cualquier HTTP; con él responde el simulador.
 * - Los comprobantes simulados también llevan el prefijo "sim_": los reales
 *   y los simulados nunca se operan con el modo contrario.
 * - Sólo con APP_ENV local o testing; con otro la app no arranca.
 */
final class PacSetupSimulation
{
    public const ORGANIZATION_PREFIX = 'sim_';

    /** Claramente falsa; con el prefijo de Test para que la readiness local la acepte. */
    public const TEST_KEY = 'sk_test_simulated';

    /** @var list<string> */
    public const ALLOWED_ENVIRONMENTS = ['local', 'testing'];

    /** ¿El alta de la organización se simula? */
    public static function enabled(): bool
    {
        return (bool) config('billing.simulate_pac_setup', false) || self::facturapi();
    }

    /** ¿Facturapi completo se simula? (FACTURAPI_SIMULATE) */
    public static function facturapi(): bool
    {
        return (bool) config('services.facturapi.simulate', false);
    }

    /** Lo llama BillingServiceProvider::boot(): falla al arrancar fuera de local/testing. */
    public static function assertAllowedIn(string $environment): void
    {
        if (in_array($environment, self::ALLOWED_ENVIRONMENTS, true)) {
            return;
        }

        if (self::facturapi()) {
            throw new RuntimeException(sprintf(
                'FACTURAPI_SIMULATE=true sólo se permite con APP_ENV=local o testing (APP_ENV=%s). '
                .'Ponla en false en el .env y vuelve a cachear la configuración: con ella los CFDI son simulados y no tienen validez fiscal.',
                $environment,
            ));
        }

        if (self::enabled()) {
            throw new RuntimeException(sprintf(
                'BILLING_SIMULATE_PAC_SETUP=true sólo se permite con APP_ENV=local o testing (APP_ENV=%s). '
                .'Ponla en false en el .env y vuelve a cachear la configuración: con ella las empresas se dan de alta en una organización de Facturapi simulada.',
                $environment,
            ));
        }
    }

    public static function organizationIdFor(Company $company): string
    {
        return self::ORGANIZATION_PREFIX.$company->uuid;
    }

    public static function isSimulatedId(?string $organizationId): bool
    {
        return is_string($organizationId) && str_starts_with($organizationId, self::ORGANIZATION_PREFIX);
    }

    /**
     * Un comprobante simulado con Facturapi real, o uno real con Facturapi
     * simulado: no se opera. Devuelve el motivo, o null si corresponde.
     */
    public static function mismatch(?string $externalId): ?string
    {
        if (blank($externalId) || self::isSimulatedId($externalId) === self::facturapi()) {
            return null;
        }

        return self::facturapi()
            ? 'Este comprobante es real y Facturapi está en modo simulado. Apaga FACTURAPI_SIMULATE para operarlo.'
            : 'Este comprobante es simulado, sin validez fiscal, y no existe en Facturapi; no se puede operar.';
    }

    /**
     * Rechaza antes de reservar o marcar nada si la empresa opera con una
     * organización simulada (salvo con FACTURAPI_SIMULATE) o si el
     * comprobante es del modo contrario.
     *
     * @throws PacSimulatedOrganizationException
     */
    public static function assertCompanyNotSimulated(int $companyId, ?string $externalId = null): void
    {
        if (($mismatch = self::mismatch($externalId)) !== null) {
            throw new PacSimulatedOrganizationException($mismatch);
        }

        if (self::facturapi()) {
            return;
        }

        $organizationId = FacturapiOrganization::query()->where('company_id', $companyId)->value('organization_id');

        if (self::isSimulatedId($organizationId)) {
            throw new PacSimulatedOrganizationException;
        }
    }
}
