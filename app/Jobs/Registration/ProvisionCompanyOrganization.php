<?php

namespace App\Jobs\Registration;

use App\Enums\CompanyPacSetupStatus;
use App\Enums\FacturapiOrganizationAuditAction;
use App\Enums\UserRole;
use App\Exceptions\Billing\PacAuthenticationException;
use App\Exceptions\Billing\PacConfigurationException;
use App\Exceptions\Billing\PacValidationException;
use App\Infrastructure\Billing\Facturapi\FacturapiOrganizationClient;
use App\Models\Company;
use App\Models\FacturapiOrganization;
use App\Models\FacturapiOrganizationAudit;
use App\Models\Scopes\CompanyScope;
use App\Services\Billing\Exceptions\TestKeyOwnerMismatch;
use App\Services\Billing\FacturapiOrganizationAuditor;
use App\Services\Billing\FacturapiOrganizationProvisioner;
use App\Services\Company\UpdateCompanyFiscalDataService;
use App\Support\Billing\FacturapiUserKey;
use App\Support\Billing\PacSetupSimulation;
use App\Support\Registration\OrganizationName;
use App\Support\Registration\PacSetupState;
use App\Support\Tenant\CurrentTenant;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Registro de clientes — Alta automática de la organización Test de
 * Facturapi de una empresa registrada por su dueño.
 *
 * Corre sólo si la empresa tiene sus datos fiscales, un client con el
 * correo verificado y el alta pendiente. Pasos (cada uno se salta si ya
 * está hecho, así que es idempotente y reanudable):
 *   1. Organización: si la empresa ya tiene una, se usa (nunca se crea una
 *      segunda). Si no, se busca por el nombre único (OrganizationName) por
 *      si una respuesta ambigua anterior la creó; si no aparece, se crea.
 *   2. Llave Test (FacturapiOrganizationProvisioner::storeTestKey).
 *   3. PUT /legal con los datos de la empresa: legal.name = nombre comercial.
 *   4. ready.
 *
 * - Tope global diario (billing.self_registration_daily_org_limit) de
 *   organizaciones creadas por esta vía; al llegar, el job se vuelve a
 *   encolar para el día siguiente y se registra en el log.
 * - Fallos transitorios (red, 5xx, 429): se relanzan y la cola reintenta con
 *   backoff; al agotar los intentos, failed() deja failed/facturapi_unavailable.
 * - Rechazo de datos u otro fallo definitivo: failed con un código seguro
 *   (PacSetupState), nunca el mensaje crudo de Facturapi.
 * - Auditoría con source = self_registration.
 * - Con BILLING_SIMULATE_PAC_SETUP (sólo local/testing) no llama a
 *   Facturapi: organización "sim_<uuid>" de relleno (simulate()).
 */
class ProvisionCompanyOrganization implements ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    public function __construct(public readonly int $companyId) {}

    /** @return list<int> segundos entre intentos */
    public function backoff(): array
    {
        return [60, 300, 900, 3600];
    }

    public function handle(
        CurrentTenant $tenant,
        FacturapiOrganizationProvisioner $provisioner,
        FacturapiOrganizationClient $client,
        UpdateCompanyFiscalDataService $fiscal,
        FacturapiOrganizationAuditor $auditor,
    ): void {
        $company = Company::query()->find($this->companyId);

        if ($company === null || ! $this->shouldRun($company)) {
            return;
        }

        // Desarrollo local sin User Key (BILLING_SIMULATE_PAC_SETUP). Una
        // organización real nunca se reemplaza: con ella sigue el alta normal.
        if (PacSetupSimulation::enabled() && ! $this->hasRealOrganization($company)) {
            $this->simulate($company, $tenant, $auditor);

            return;
        }

        if (($violation = FacturapiUserKey::fromConfig()->violation()) !== null) {
            Log::error('self_registration.user_key_unavailable', ['company_id' => $company->id, 'violation' => $violation]);
            $this->markFailed($company, PacSetupState::UNAVAILABLE);

            return;
        }

        $lock = Cache::lock(FacturapiOrganizationProvisioner::lockKey($company->id), 120);

        if (! $lock->get()) {
            // Otra creación (el comando u otro job) está en curso.
            $this->release(60);

            return;
        }

        $previousTenant = $tenant->id();
        $tenant->set($company->id);

        try {
            $this->provision($company, $provisioner, $client, $fiscal, $auditor);
        } finally {
            $lock->release();
            $previousTenant === null ? $tenant->clear() : $tenant->set($previousTenant);
        }
    }

    /** Agotados los reintentos de un fallo transitorio. */
    public function failed(?Throwable $exception): void
    {
        $company = Company::query()->find($this->companyId);

        if ($company !== null && $company->pac_setup_status !== CompanyPacSetupStatus::Ready) {
            Log::warning('self_registration.org_setup_failed', [
                'company_id' => $this->companyId,
                'code' => PacSetupState::UNAVAILABLE,
                'exception' => $exception === null ? null : $exception::class,
            ]);
            $this->markFailed($company, PacSetupState::UNAVAILABLE);
        }
    }

    private function hasRealOrganization(Company $company): bool
    {
        $organizationId = FacturapiOrganization::withoutGlobalScope(CompanyScope::class)
            ->where('company_id', $company->id)
            ->value('organization_id');

        return $organizationId !== null && ! PacSetupSimulation::isSimulatedId($organizationId);
    }

    /**
     * Alta simulada: organización "sim_<uuid>" con los datos fiscales de la
     * empresa y una llave Test de relleno, sin llamar a Facturapi. Si ya
     * tiene la simulada, la vuelve a usar. Auditoría con source = simulation;
     * no cuenta contra el tope diario (que sólo cuenta self_registration).
     */
    private function simulate(Company $company, CurrentTenant $tenant, FacturapiOrganizationAuditor $auditor): void
    {
        $previousTenant = $tenant->id();
        $tenant->set($company->id);

        try {
            DB::transaction(function () use ($company, $auditor): void {
                $source = FacturapiOrganizationAudit::SOURCE_SIMULATION;

                if (! FacturapiOrganization::query()->where('company_id', $company->id)->exists()) {
                    $organization = new FacturapiOrganization([
                        'organization_id' => PacSetupSimulation::organizationIdFor($company),
                        'legal_name' => $company->legal_name,
                        'legal_trade_name' => $company->trade_name,
                        'legal_tax_id' => $company->rfc,
                        'legal_tax_system' => $company->fiscal_regime,
                        'legal_zip' => $company->postal_code,
                        'has_certificate' => false,
                        'has_logo' => false,
                        'is_production_ready' => false,
                        'snapshot_at' => now(),
                    ]);
                    $organization->company_id = $company->id;
                    $organization->setTestSecretKey(PacSetupSimulation::TEST_KEY)->save();

                    $auditor->record($company->id, $organization->organization_id, FacturapiOrganizationAuditAction::OrganizationCreated, null, ['simulated' => true], $source);
                    $auditor->record($company->id, $organization->organization_id, FacturapiOrganizationAuditAction::TestKeyStored, null, ['key_hint' => $organization->test_key_hint], $source);
                }

                $company->forceFill([
                    'pac_setup_status' => CompanyPacSetupStatus::Ready,
                    'pac_setup_error' => null,
                    'pac_setup_updated_at' => now(),
                ])->save();
            });
        } finally {
            $previousTenant === null ? $tenant->clear() : $tenant->set($previousTenant);
        }

        Log::info('self_registration.org_simulated', ['company_id' => $company->id]);
    }

    private function shouldRun(Company $company): bool
    {
        return in_array($company->pac_setup_status, [CompanyPacSetupStatus::Pending, CompanyPacSetupStatus::Creating], true)
            && $company->hasFiscalIdentity()
            && $company->users()
                ->where('role', UserRole::Client->value)
                ->whereNotNull('email_verified_at')
                ->exists();
    }

    private function provision(
        Company $company,
        FacturapiOrganizationProvisioner $provisioner,
        FacturapiOrganizationClient $client,
        UpdateCompanyFiscalDataService $fiscal,
        FacturapiOrganizationAuditor $auditor,
    ): void {
        $source = FacturapiOrganizationAudit::SOURCE_SELF_REGISTRATION;
        $organization = FacturapiOrganization::query()->where('company_id', $company->id)->first();

        if ($organization === null && $this->dailyLimitReached($company)) {
            return;
        }

        $this->markStatus($company, CompanyPacSetupStatus::Creating);

        try {
            if ($organization === null) {
                $name = OrganizationName::for($company);
                $existing = $provisioner->organizationsNamed($name);

                if (count($existing) > 1) {
                    $this->giveUp($company, PacSetupState::NAME_CONFLICT, null);

                    return;
                }

                $organization = $existing !== []
                    ? $provisioner->link($company, $existing[0], ['name' => $name, 'linked_existing' => true], $source)
                    : $provisioner->create($company, $name, $source);
            }

            if ($organization->test_secret_key === null) {
                $provisioner->storeTestKey($organization, $source);
            }

            $payload = $fiscal->legalPayloadFor($company->refresh());
            $snapshot = $client->updateLegal($organization->organization_id, $payload);
            $organization->fill($snapshot->toAttributes())->save();
            $auditor->record($company->id, $organization->organization_id, FacturapiOrganizationAuditAction::LegalUpdated, null, [
                'fields' => array_keys($payload),
            ], $source);
        } catch (PacValidationException $e) {
            $this->giveUp($company, PacSetupState::REJECTED_DATA, $e);

            return;
        } catch (TestKeyOwnerMismatch $e) {
            $this->giveUp($company, PacSetupState::TEST_KEY_UNAVAILABLE, $e);

            return;
        } catch (PacConfigurationException|PacAuthenticationException $e) {
            $this->giveUp($company, PacSetupState::UNAVAILABLE, $e);

            return;
        }

        $company->forceFill([
            'pac_setup_status' => CompanyPacSetupStatus::Ready,
            'pac_setup_error' => null,
            'pac_setup_updated_at' => now(),
        ])->save();
    }

    /**
     * Cuenta las organizaciones creadas hoy por el alta automática (todas
     * las empresas). Al llegar al tope, se vuelve a encolar para mañana.
     */
    private function dailyLimitReached(Company $company): bool
    {
        $limit = max(0, (int) config('billing.self_registration_daily_org_limit', 20));
        // Conteo global (todas las empresas): consulta directa a la tabla, sin
        // el scope de empresa del modelo.
        $created = DB::table('facturapi_organization_audits')
            ->where('source', FacturapiOrganizationAudit::SOURCE_SELF_REGISTRATION)
            ->where('action', FacturapiOrganizationAuditAction::OrganizationCreated->value)
            ->where('created_at', '>=', now()->startOfDay())
            ->count();

        if ($created < $limit) {
            return false;
        }

        Log::warning('self_registration.daily_org_limit_reached', [
            'company_id' => $company->id,
            'limit' => $limit,
        ]);

        $this->markStatus($company, CompanyPacSetupStatus::Pending);
        self::dispatch($company->id)->delay(now()->addDay()->startOfDay()->addMinutes(random_int(1, 60)));

        return true;
    }

    private function giveUp(Company $company, string $code, ?Throwable $exception): void
    {
        Log::warning('self_registration.org_setup_failed', [
            'company_id' => $company->id,
            'code' => $code,
            'exception' => $exception === null ? null : $exception::class,
        ]);

        $this->markFailed($company, $code);
    }

    private function markFailed(Company $company, string $code): void
    {
        $company->forceFill([
            'pac_setup_status' => CompanyPacSetupStatus::Failed,
            'pac_setup_error' => $code,
            'pac_setup_updated_at' => now(),
        ])->save();
    }

    private function markStatus(Company $company, CompanyPacSetupStatus $status): void
    {
        if ($company->pac_setup_status !== $status) {
            $company->forceFill(['pac_setup_status' => $status, 'pac_setup_updated_at' => now()])->save();
        }
    }
}
