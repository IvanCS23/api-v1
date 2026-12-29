<?php

namespace App\Services\Registration;

use App\Enums\ClientPackageStatus;
use App\Enums\CompanyPacSetupStatus;
use App\Enums\OrderKind;
use App\Enums\OrderStatus;
use App\Models\ClientPackage;
use App\Models\Company;
use App\Models\FacturapiOrganization;
use App\Models\Order;
use App\Models\Package;
use App\Models\User;
use App\Services\Bills\ContractedPlans;
use App\Services\Bills\Data\ContractedPlan;
use App\Services\Bills\Data\StampBalance;
use App\Services\Registration\Exceptions\TrialAlreadyGranted;
use App\Services\Registration\Exceptions\TrialNotAvailableInLive;
use App\Services\Registration\Exceptions\TrialRequirementsMissing;
use App\Services\Subscriptions\BillingCalendar;
use App\Support\Billing\PacEnvironment;
use App\Support\Billing\PacSetupSimulation;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Registro de clientes: paquete de prueba de la empresa. No se otorga al
 * registrarse: lo activa su client (activate) cuando ya puede usarlo.
 *
 * - Orden kind = trial, monto 0, pagada al crearse (clients_has_packages
 *   exige order_id).
 * - Vigencia: config('billing.trial_days') días, contando hoy.
 * - Una sola vez por empresa: company_trials.company_id es único; la
 *   revisión previa sólo da un error claro antes de tocar la base.
 * - Sólo se consume en facturas Test (ContractedPlans lo ignora en Live), así
 *   que una empresa en Live no la puede activar.
 */
final class TrialPackageService
{
    public const REQUIREMENT_EMAIL = 'email_verified';

    public const REQUIREMENT_FISCAL_DATA = 'fiscal_data';

    /** El alta automática (autorregistro) todavía no termina. */
    public const REQUIREMENT_PAC_SETUP = 'pac_setup';

    /** Sin organización de Facturapi vinculada con llave Test (la vincula el operador). */
    public const REQUIREMENT_PAC_ORGANIZATION = 'pac_organization';

    public function __construct(
        private readonly BillingCalendar $calendar,
        private readonly ContractedPlans $plans,
    ) {}

    /**
     * Activa la prueba de la empresa del client. La fila de la empresa se
     * bloquea: de dos clics simultáneos, el segundo ya la ve otorgada.
     *
     * @throws TrialAlreadyGranted
     * @throws TrialNotAvailableInLive
     * @throws TrialRequirementsMissing
     */
    public function activate(User $user): ClientPackage
    {
        return DB::transaction(function () use ($user): ClientPackage {
            $company = Company::query()->whereKey($user->company_id)->lockForUpdate()->firstOrFail();

            if ($this->alreadyGranted($company)) {
                throw new TrialAlreadyGranted($company->id);
            }

            $organization = $this->organization($company);

            if (! $this->operatesInTest($organization)) {
                throw new TrialNotAvailableInLive($company->id);
            }

            $missing = $this->missingRequirements($company, $user, $organization);

            if ($missing !== []) {
                throw new TrialRequirementsMissing($missing);
            }

            return $this->grant($company, $user);
        });
    }

    /**
     * Estado de la prueba para GET /api/billing/stamps:
     * - available:   no se ha activado (missing_requirements dice qué falta).
     * - unavailable: no se ha activado y la empresa opera en Live.
     * - active:      vigente y con facturas.
     * - exhausted:   ya se gastaron todas (aunque también haya vencido).
     * - expired:     venció con facturas sin usar.
     * - used:        ya se otorgó y no sirve por otra razón (empresa en Live).
     *
     * `active` es true mientras cuente en el saldo ($balance, del ambiente de
     * la empresa), aunque ya no le queden facturas.
     *
     * @return array{active: bool, status: string, missing_requirements: list<string>, total: int, used: int, remaining: int, expires_at: ?string}
     */
    public function stateFor(Company $company, User $user, StampBalance $balance): array
    {
        if (! $this->alreadyGranted($company)) {
            $total = (int) $this->package()->stamps;
            $organization = $this->organization($company);
            $available = $this->operatesInTest($organization);

            return [
                'active' => false,
                'status' => $available ? 'available' : 'unavailable',
                'missing_requirements' => $available ? $this->missingRequirements($company, $user, $organization) : [],
                'total' => $total,
                'used' => 0,
                'remaining' => $total,
                'expires_at' => null,
            ];
        }

        $trial = $this->plans->trialFor($company->id);
        $active = collect($balance->plans)->contains(fn (ContractedPlan $plan): bool => $plan->trial);

        return [
            'active' => $active,
            'status' => match (true) {
                $trial === null => 'used',
                ! $trial->hasStamps() => 'exhausted',
                $trial->expiresAt?->toDateString() < $this->calendar->today()->toDateString() => 'expired',
                $active => 'active',
                default => 'used',
            },
            'missing_requirements' => [],
            'total' => (int) $trial?->total,
            'used' => (int) $trial?->used,
            'remaining' => (int) $trial?->remaining(),
            'expires_at' => $trial?->expiresAt?->toDateString(),
        ];
    }

    /**
     * @throws TrialAlreadyGranted
     */
    public function grant(Company $company, User $user): ClientPackage
    {
        $package = $this->package();

        try {
            return DB::transaction(function () use ($company, $user, $package): ClientPackage {
                if ($this->alreadyGranted($company)) {
                    throw new TrialAlreadyGranted($company->id);
                }

                $order = Order::query()->create([
                    'user_id' => $user->id,
                    'company_id' => $company->id,
                    'package_id' => $package->id,
                    'kind' => OrderKind::Trial,
                    'status' => OrderStatus::Paid,
                    'amount' => 0,
                    'currency' => $package->currency,
                    'paid_at' => now(),
                ]);

                DB::table('company_trials')->insert([
                    'company_id' => $company->id,
                    'order_id' => $order->id,
                    'created_at' => now(),
                ]);

                $start = $this->calendar->today();

                return ClientPackage::query()->create([
                    'user_id' => $user->id,
                    'company_id' => $company->id,
                    'package_id' => $package->id,
                    'order_id' => $order->id,
                    'status' => ClientPackageStatus::Active,
                    'stamps_total' => (int) $package->stamps,
                    'start_date' => $start->toDateString(),
                    'end_date' => $start->addDays(max(1, (int) config('billing.trial_days', 30)) - 1)->toDateString(),
                ]);
            });
        } catch (UniqueConstraintViolationException) {
            throw new TrialAlreadyGranted($company->id);
        }
    }

    private function package(): Package
    {
        return Package::query()->where('code', Package::TRIAL_CODE)->where('is_trial', true)->sole();
    }

    private function alreadyGranted(Company $company): bool
    {
        return DB::table('company_trials')->where('company_id', $company->id)->exists();
    }

    private function organization(Company $company): ?FacturapiOrganization
    {
        return FacturapiOrganization::query()->where('company_id', $company->id)->first();
    }

    /** Se lee sin descifrar: aquí sólo importa si existe. */
    private function hasTestKey(?FacturapiOrganization $organization): bool
    {
        return filled($organization?->getRawOriginal('test_secret_key'));
    }

    /** Sin organización cuenta como Test; un ambiente inválido no. */
    private function operatesInTest(?FacturapiOrganization $organization): bool
    {
        return PacEnvironment::forOrganization($organization) === PacEnvironment::TEST;
    }

    /**
     * Lo mismo que se exige para emitir en Test: el alta automática terminada
     * (si la empresa la tiene) y una organización vinculada con su llave.
     * Mientras el alta no termina sólo se pide eso: ella vincula la organización.
     * Con FACTURAPI_SIMULATE se emite sin organización ni llave: no se piden.
     *
     * @return list<string>
     */
    private function missingRequirements(Company $company, User $user, ?FacturapiOrganization $organization): array
    {
        $simulated = PacSetupSimulation::facturapi();
        $setupPending = ! $simulated && ! in_array($company->pac_setup_status, [null, CompanyPacSetupStatus::Ready], true);

        return array_keys(array_filter([
            self::REQUIREMENT_EMAIL => $user->email_verified_at === null,
            self::REQUIREMENT_FISCAL_DATA => ! $company->hasFiscalIdentity(),
            self::REQUIREMENT_PAC_SETUP => $setupPending,
            self::REQUIREMENT_PAC_ORGANIZATION => ! $simulated && ! $setupPending && ! $this->hasTestKey($organization),
        ]));
    }
}
