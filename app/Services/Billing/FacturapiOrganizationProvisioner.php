<?php

namespace App\Services\Billing;

use App\Enums\FacturapiOrganizationAuditAction;
use App\Exceptions\Billing\PacException;
use App\Infrastructure\Billing\Facturapi\FacturapiOrganizationClient;
use App\Infrastructure\Billing\Facturapi\FacturapiOrganizationSnapshot;
use App\Infrastructure\Billing\Facturapi\FacturapiProviderResolver;
use App\Models\Company;
use App\Models\FacturapiOrganization;
use App\Services\Billing\Exceptions\TestKeyOwnerMismatch;
use Illuminate\Http\Client\ConnectionException;

/**
 * Crear, guardar y reanudar la organización de Facturapi de una empresa
 * con la User Key. Lo usan el comando del operador
 * (billing:facturapi-create-organization) y el alta automática del registro
 * de clientes (ProvisionCompanyOrganization), para no duplicar la lógica.
 *
 * `POST /organizations` no es idempotente:
 * - create() guarda el id en cuanto Facturapi responde, antes de pedir la
 *   llave Test; si algo falla después, la fila queda sin llave y
 *   storeTestKey() completa el resto sin volver a crear;
 * - una respuesta ambigua (ConnectionException) puede haberla creado: quien
 *   llama busca por nombre (organizationsNamed) antes de intentar otra vez
 *   y, si la encuentra, la vincula con link().
 *
 * Quien llama toma el lock por empresa
 * (lockKey()) y fija el tenant.
 */
final class FacturapiOrganizationProvisioner
{
    public function __construct(
        private readonly FacturapiOrganizationClient $client,
        private readonly FacturapiProviderResolver $providers,
        private readonly FacturapiOrganizationAuditor $auditor,
    ) {}

    /** Lock compartido por el comando y el job: una creación por empresa a la vez. */
    public static function lockKey(int $companyId): string
    {
        return "billing:facturapi-create-organization:{$companyId}";
    }

    /**
     * @return list<FacturapiOrganizationSnapshot>
     *
     * @throws PacException|ConnectionException
     */
    public function organizationsNamed(string $name): array
    {
        return $this->client->organizationsNamed($name);
    }

    /**
     * POST /organizations y guarda el id de inmediato.
     *
     * @throws ConnectionException respuesta ambigua: pudo haberse creado
     * @throws PacException Facturapi no la creó
     */
    public function create(Company $company, string $name, ?string $source = null): FacturapiOrganization
    {
        return $this->link($company, $this->client->createOrganization($name), ['name' => $name], $source);
    }

    /**
     * Guarda la organización (recién creada o encontrada por nombre tras una
     * respuesta ambigua) y audita su creación.
     *
     * @param  array<string, mixed>  $metadata
     */
    public function link(Company $company, FacturapiOrganizationSnapshot $snapshot, array $metadata, ?string $source = null): FacturapiOrganization
    {
        $organization = new FacturapiOrganization($snapshot->toAttributes());
        $organization->company_id = $company->id;
        $organization->save();
        $this->auditor->record($company->id, $snapshot->id, FacturapiOrganizationAuditAction::OrganizationCreated, null, $metadata, $source);

        return $organization;
    }

    /**
     * Obtiene la llave Test (GET /apikeys/test, nunca se renueva), comprueba
     * con GET /organizations/me que sea de esta organización y la guarda
     * cifrada.
     *
     * @throws PacException|ConnectionException
     * @throws TestKeyOwnerMismatch
     */
    public function storeTestKey(FacturapiOrganization $organization, ?string $source = null): FacturapiOrganization
    {
        $key = $this->client->testApiKey($organization->organization_id);
        $owner = $this->providers->forKey($key)->currentOrganization();

        if ($owner->id !== $organization->organization_id) {
            throw new TestKeyOwnerMismatch($owner->id);
        }

        $organization->fill($owner->toAttributes());
        $organization->setTestSecretKey($key)->save();
        $this->auditor->record(
            $organization->company_id,
            $organization->organization_id,
            FacturapiOrganizationAuditAction::TestKeyStored,
            null,
            ['key_hint' => $organization->test_key_hint],
            $source,
        );

        return $organization;
    }
}
