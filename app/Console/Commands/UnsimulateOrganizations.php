<?php

namespace App\Console\Commands;

use App\Enums\CompanyPacSetupStatus;
use App\Models\Company;
use App\Models\FacturapiOrganization;
use App\Models\Scopes\CompanyScope;
use App\Services\Registration\OrganizationProvisioningDispatcher;
use App\Support\Billing\FacturapiUserKey;
use App\Support\Billing\PacSetupSimulation;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Quita las organizaciones simuladas (BILLING_SIMULATE_PAC_SETUP, id
 * "sim_…") para que sus empresas se den de alta de verdad cuando haya User
 * Key. Borra sólo filas cuyo id empieza con "sim_" (nunca una organización
 * real) y regresa sus empresas a pac_setup_status = pending. La auditoría se
 * conserva como historial.
 *
 * Con la simulación apagada y una User Key válida encola el alta real de
 * cada empresa; si no, quedan en pending y lo dice.
 *
 * Sin --apply sólo lista.
 */
class UnsimulateOrganizations extends Command
{
    /**
     * @var string
     */
    protected $signature = 'billing:unsimulate-organizations
        {--company= : Sólo esta empresa (id)}
        {--apply : Borra las organizaciones simuladas; sin esta opción sólo las lista}';

    /**
     * @var string
     */
    protected $description = 'Quita las organizaciones de Facturapi simuladas (sim_…) y regresa sus empresas a pending (nunca toca organizaciones reales).';

    public function handle(OrganizationProvisioningDispatcher $provisioning): int
    {
        $companyId = $this->option('company');

        if ($companyId !== null && ! ctype_digit((string) $companyId)) {
            $this->error('--company debe ser el id numérico de la empresa.');

            return self::FAILURE;
        }

        $this->info('Organizaciones de Facturapi simuladas'.($this->option('apply') ? '' : ' — dry-run'));

        $organizations = $this->simulated($companyId === null ? null : (int) $companyId);

        if ($organizations->isEmpty()) {
            $this->info('No hay organizaciones simuladas'.($companyId === null ? '' : " en la empresa {$companyId}").'.');

            return self::SUCCESS;
        }

        $companies = Company::query()->whereIn('id', $organizations->pluck('company_id'))->get()->keyBy('id');

        $this->table(['Empresa', 'Nombre', 'Organización', 'Alta'], $organizations->map(fn (FacturapiOrganization $organization): array => [
            $organization->company_id,
            $companies[$organization->company_id]?->trade_name ?? '',
            $organization->organization_id,
            $companies[$organization->company_id]?->pac_setup_status?->value ?? '',
        ])->all());

        if (! $this->option('apply')) {
            $this->warn('Dry-run: no se borró nada. Repite con --apply para quitarlas.');

            return self::SUCCESS;
        }

        foreach ($organizations as $organization) {
            DB::transaction(function () use ($organization): void {
                // Por id y con el id de organización simulado: nunca otra fila.
                DB::table('facturapi_organizations')
                    ->where('id', $organization->id)
                    ->where('organization_id', $organization->organization_id)
                    ->delete();

                Company::query()->whereKey($organization->company_id)->update([
                    'pac_setup_status' => CompanyPacSetupStatus::Pending->value,
                    'pac_setup_error' => null,
                    'pac_setup_updated_at' => now(),
                ]);
            });
        }

        $this->info(sprintf('Quitadas: %d. Sus empresas quedaron en pending.', $organizations->count()));
        $this->queueRealSetup($organizations, $provisioning);

        return self::SUCCESS;
    }

    /** @return Collection<int, FacturapiOrganization> */
    private function simulated(?int $companyId): Collection
    {
        // LIKE trata "_" como comodín: el prefijo exacto se confirma en PHP.
        return FacturapiOrganization::withoutGlobalScope(CompanyScope::class)
            ->where('organization_id', 'like', 'sim%')
            ->when($companyId !== null, fn ($query) => $query->where('company_id', $companyId))
            ->orderBy('company_id')
            ->get()
            ->filter(fn (FacturapiOrganization $organization): bool => PacSetupSimulation::isSimulatedId($organization->organization_id))
            ->values();
    }

    /** @param  Collection<int, FacturapiOrganization>  $organizations */
    private function queueRealSetup(Collection $organizations, OrganizationProvisioningDispatcher $provisioning): void
    {
        if (PacSetupSimulation::enabled()) {
            $this->warn((PacSetupSimulation::facturapi() ? 'FACTURAPI_SIMULATE' : 'BILLING_SIMULATE_PAC_SETUP').' sigue en true: el alta volvería a simular. Ponla en false y vuelve a disparar el alta (por ejemplo, desde los datos fiscales del registro).');

            return;
        }

        if (($violation = FacturapiUserKey::fromConfig()->violation()) !== null) {
            $this->warn("Sin User Key válida ({$violation}) no se encola el alta. Configura FACTURAPI_USER_KEY y repite el alta de cada empresa.");

            return;
        }

        $queued = 0;

        foreach (Company::query()->whereIn('id', $organizations->pluck('company_id'))->get() as $company) {
            $queued += $provisioning->dispatchIfReady($company) ? 1 : 0;
        }

        $this->info("Alta real encolada para {$queued} empresa(s).");
    }
}
