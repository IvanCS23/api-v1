<?php

namespace App\Infrastructure\Billing\Facturapi;

use App\Contracts\Billing\PacProviderResolver;
use App\Exceptions\Billing\PacConfigurationException;
use App\Exceptions\Billing\PacOrganizationMismatchException;
use App\Exceptions\Billing\PacSimulatedOrganizationException;
use App\Models\Company;
use App\Models\FacturapiOrganization;
use App\Models\Invoice;
use App\Support\Billing\PacCredentialGuard;
use App\Support\Billing\PacEnvironment;
use App\Support\Billing\PacEnvironmentAccess;
use App\Support\Billing\PacOrganizationAccess;
use App\Support\Billing\PacSetupSimulation;
use SensitiveParameter;

/**
 * Fase 6.27: FacturapiProvider con la organización y la llave de la
 * empresa. FacturapiOrganization usa el scope de tenant, así que con el
 * tenant de otra empresa no se encuentra y el provider queda sin
 * organización: falla cerrado antes de cualquier HTTP.
 *
 * Fase 6.31: la llave sale del ambiente con el que se opera. Para una
 * factura es el fijado en su primera reserva (o, antes de ella, el de la
 * empresa); por eso los servicios construyen el provider después de
 * reservar, con la factura reservada.
 */
final class FacturapiProviderResolver implements PacProviderResolver
{
    /**
     * Si la factura es de otra organización (o está archivada), el provider
     * rechaza toda operación antes del HTTP con
     * PacOrganizationMismatchException; name() sigue respondiendo.
     */
    public function forInvoice(Invoice $invoice): FacturapiProvider
    {
        $organization = $this->organization((int) $invoice->company_id);
        $status = PacOrganizationAccess::status($invoice, $organization?->organization_id);

        $companyEnvironment = PacEnvironment::forOrganization($organization);

        return $this->provider(
            (int) $invoice->company_id,
            $organization,
            PacEnvironment::forInvoice($invoice, $organization),
            match (true) {
                PacOrganizationAccess::isBlocked($status) => new PacOrganizationMismatchException(
                    (int) $invoice->id,
                    $invoice->pac_organization_id,
                    $organization?->organization_id,
                    $status === PacOrganizationAccess::ARCHIVED,
                ),
                // Fase 6.31: una factura de otro ambiente (o con operaciones
                // previas sin ambiente) se rechaza antes del HTTP.
                PacEnvironmentAccess::isBlocked(PacEnvironmentAccess::status($invoice, $companyEnvironment)) => PacEnvironmentAccess::exceptionFor($invoice, $companyEnvironment),
                default => null,
            },
        );
    }

    public function forCompany(int $companyId): FacturapiProvider
    {
        $organization = $this->organization($companyId);

        return $this->provider($companyId, $organization, PacEnvironment::forOrganization($organization));
    }

    /**
     * Fase 6.27b: provider con una llave suelta, sin organización exigida.
     * Sólo para que los comandos del operador comprueben a qué organización
     * pertenece una llave (GET /organizations/me) antes de guardarla.
     * Fase 6.31: con el ambiente de esa llave (Test por omisión).
     */
    public function forKey(#[SensitiveParameter] string $testKey, string $environment = PacEnvironment::TEST): FacturapiProvider
    {
        // Con Facturapi simulado no hay a quién preguntar de quién es la llave.
        if (PacSetupSimulation::facturapi()) {
            throw new PacSimulatedOrganizationException(FacturapiOrganizationClient::SIMULATE_REJECTION);
        }

        return new FacturapiProvider(
            baseUrl: (string) config('services.facturapi.base_url'),
            apiKey: $testKey,
            timeout: (int) config('services.facturapi.timeout'),
            connectTimeout: (int) config('services.facturapi.connect_timeout'),
            environment: $environment,
            stampTimezone: config('billing.facturapi.stamp_timezone'),
        );
    }

    private function organization(int $companyId): ?FacturapiOrganization
    {
        return FacturapiOrganization::query()->where('company_id', $companyId)->first();
    }

    /** Con FACTURAPI_SIMULATE la empresa puede no tener organización: se usa la que le daría el alta simulada. */
    private function organizationId(int $companyId, ?FacturapiOrganization $organization): ?string
    {
        if ($organization !== null || ! PacSetupSimulation::facturapi()) {
            return $organization?->organization_id;
        }

        $company = Company::query()->find($companyId);

        return $company === null ? null : PacSetupSimulation::organizationIdFor($company);
    }

    private function provider(int $companyId, ?FacturapiOrganization $organization, ?string $environment, ?PacConfigurationException $blockedBy = null): FacturapiProvider
    {
        return new FacturapiProvider(
            baseUrl: (string) config('services.facturapi.base_url'),
            apiKey: PacCredentialGuard::keyFor($organization, $environment),
            timeout: (int) config('services.facturapi.timeout'),
            connectTimeout: (int) config('services.facturapi.connect_timeout'),
            environment: $environment,
            stampTimezone: config('billing.facturapi.stamp_timezone'),
            organizationId: $this->organizationId($companyId, $organization),
            organizationRequired: true,
            blockedBy: $blockedBy,
        );
    }
}
