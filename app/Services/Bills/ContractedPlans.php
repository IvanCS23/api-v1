<?php

namespace App\Services\Bills;

use App\Enums\BillStatusKey;
use App\Enums\ClientPackageStatus;
use App\Enums\SubscriptionStatusCode;
use App\Models\BillStatus;
use App\Models\SubscriptionStatus;
use App\Services\Bills\Data\ContractedPlan;
use App\Services\Subscriptions\BillingCalendar;
use App\Support\Billing\PacEnvironment;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * ÚNICO punto que conoce las tablas del módulo de Paquetes y Suscripciones (FAC-20).
 * Devuelve los planes vigentes de una empresa con lo ya consumido de cada uno.
 *
 * - El dueño del saldo es la empresa (company_id): los Clients de la empresa
 *   compran, y cualquier usuario de la empresa que pueda facturar gasta.
 * - Lo consumido se cuenta en bills (pending, stamped, cancelled), no en
 *   clients_has_packages.stamps_used, que ya no se escribe.
 * - Premium es solo una fila en subscriptions (no crea clients_has_packages),
 *   así que no se cuenta dos veces.
 */
class ContractedPlans
{
    // clients_has_packages
    protected const CHP_TABLE = 'clients_has_packages';

    protected const CHP_OWNER = 'company_id';

    protected const CHP_PACKAGE = 'package_id';

    // Facturas compradas: copia de packages.stamps al momento de la compra.
    protected const CHP_TOTAL = 'stamps_total';

    protected const CHP_STARTS = 'start_date';

    protected const CHP_ENDS = 'end_date';

    // subscriptions
    protected const SUB_TABLE = 'subscriptions';

    protected const SUB_OWNER = 'company_id';

    protected const SUB_STARTS = 'start_date';

    protected const SUB_ENDS = 'end_date';

    public function __construct(protected BillingCalendar $calendar) {}

    /**
     * Planes vigentes, en el orden en que se consumen:
     * primero suscripciones, luego paquetes del que vence antes al que vence después
     * y, a igual vencimiento, el más antiguo.
     *
     * Registro de clientes: el paquete de prueba (packages.is_trial) sólo
     * cuenta en Test. Con $environment = live se omite; con test se gasta
     * antes que cualquier otro plan, para no consumir lo comprado con
     * facturas sin validez fiscal. Sin ambiente (null), se incluye en su
     * orden normal (resúmenes que no dependen de una factura).
     *
     * @return list<ContractedPlan>
     */
    public function activeFor(int $companyId, ?string $environment = null): array
    {
        $today = $this->calendar->today();
        $packages = $this->packages($companyId, $today);

        if ($environment === PacEnvironment::LIVE) {
            $packages = array_values(array_filter($packages, fn (ContractedPlan $plan): bool => ! $plan->trial));
        }

        if ($environment === PacEnvironment::TEST) {
            $trials = array_values(array_filter($packages, fn (ContractedPlan $plan): bool => $plan->trial));

            return [...$trials, ...$this->subscriptions($companyId, $today), ...array_values(array_filter($packages, fn (ContractedPlan $plan): bool => ! $plan->trial))];
        }

        return [...$this->subscriptions($companyId, $today), ...$packages];
    }

    /**
     * Registro de clientes: el paquete de prueba de la empresa con lo
     * consumido, aunque ya haya vencido; null si nunca lo tuvo.
     */
    public function trialFor(int $companyId): ?ContractedPlan
    {
        $row = $this->packageRows($companyId)->where('p.is_trial', true)->first();

        return $row === null ? null : $this->packagePlan($row);
    }

    /**
     * Vigente por fecha (start_date <= hoy <= end_date) y con status active,
     * aunque el comando billing:expire aún no haya corrido.
     *
     * @return list<ContractedPlan>
     */
    protected function packages(int $companyId, CarbonImmutable $today): array
    {
        $date = $today->toDateString();

        return $this->packageRows($companyId)
            ->where('chp.status', ClientPackageStatus::Active->value)
            ->whereDate('chp.'.self::CHP_STARTS, '<=', $date)
            ->whereDate('chp.'.self::CHP_ENDS, '>=', $date)
            ->get()
            ->map($this->packagePlan(...))
            ->values()
            ->all();
    }

    /** Paquetes contratados de la empresa, vigentes o no, con lo consumido de cada uno. */
    private function packageRows(int $companyId): Builder
    {
        $consuming = BillStatus::idsFor(BillStatusKey::consuming());

        $used = DB::table('bills_has_packages')
            ->join('bills', 'bills.id', '=', 'bills_has_packages.bills_id')
            ->whereIn('bills.bill_status_id', $consuming)
            ->groupBy('bills_has_packages.clients_has_packages_id')
            ->select('bills_has_packages.clients_has_packages_id', DB::raw('COUNT(*) as used'));

        return DB::table(self::CHP_TABLE.' as chp')
            ->leftJoinSub($used, 'u', 'u.clients_has_packages_id', '=', 'chp.id')
            ->join('packages as p', 'p.id', '=', 'chp.'.self::CHP_PACKAGE)
            ->where('chp.'.self::CHP_OWNER, $companyId)
            ->orderBy('chp.'.self::CHP_ENDS)
            ->orderBy('chp.id')
            ->select([
                'chp.id',
                'chp.'.self::CHP_PACKAGE.' as package_id',
                'chp.'.self::CHP_ENDS.' as expires_at',
                'chp.'.self::CHP_TOTAL.' as total',
                DB::raw('COALESCE(u.used, 0) as used'),
                'p.is_trial',
            ]);
    }

    private function packagePlan(object $r): ContractedPlan
    {
        return new ContractedPlan(
            kind: ContractedPlan::PACKAGE,
            id: (int) $r->id,
            packageId: (int) $r->package_id,
            total: (int) $r->total,
            used: (int) $r->used,
            expiresAt: CarbonImmutable::parse($r->expires_at),
            trial: (bool) $r->is_trial,
        );
    }

    /**
     * Las suscripciones (Premium) son ilimitadas. Con autorrenovación siguen
     * vigentes durante los días de gracia en que llega el cobro de renovación
     * (los mismos que espera SubscriptionService::expireDue); sin ella, solo
     * hasta end_date.
     *
     * @return list<ContractedPlan>
     */
    protected function subscriptions(int $companyId, CarbonImmutable $today): array
    {
        $consuming = BillStatus::idsFor(BillStatusKey::consuming());
        $date = $today->toDateString();
        $graceDate = $today->subDays(BillingCalendar::RENEWAL_GRACE_DAYS)->toDateString();

        $rows = DB::table(self::SUB_TABLE.' as s')
            ->where('s.'.self::SUB_OWNER, $companyId)
            ->where('s.subscription_status_id', SubscriptionStatus::idFor(SubscriptionStatusCode::Active))
            ->whereDate('s.'.self::SUB_STARTS, '<=', $date)
            ->where(fn ($q) => $q
                ->where(fn ($renewing) => $renewing
                    ->where('s.auto_renew', true)
                    ->whereDate('s.'.self::SUB_ENDS, '>=', $graceDate))
                ->orWhere(fn ($ending) => $ending
                    ->where('s.auto_renew', false)
                    ->whereDate('s.'.self::SUB_ENDS, '>=', $date)))
            ->orderBy('s.'.self::SUB_ENDS)
            ->orderBy('s.id')
            ->get(['s.id', 's.package_id', 's.'.self::SUB_ENDS.' as ends_at']);

        return $rows->map(fn ($r) => new ContractedPlan(
            kind: ContractedPlan::SUBSCRIPTION,
            id: (int) $r->id,
            packageId: (int) $r->package_id,
            total: null,
            used: DB::table('bills_has_subscriptions')
                ->join('bills', 'bills.id', '=', 'bills_has_subscriptions.bills_id')
                ->where('bills_has_subscriptions.subscriptions_id', $r->id)
                ->whereIn('bills.bill_status_id', $consuming)
                ->count(),
            expiresAt: $r->ends_at ? CarbonImmutable::parse($r->ends_at) : null,
        ))->values()->all();
    }
}
