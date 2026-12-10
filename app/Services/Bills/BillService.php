<?php

namespace App\Services\Bills;

use App\Enums\BillStatusKey;
use App\Models\Bill;
use App\Models\BillStatus;
use App\Models\Company;
use App\Models\User;
use App\Services\Bills\Data\BillReservation;
use App\Services\Bills\Data\ContractedPlan;
use App\Services\Bills\Data\StampBalance;
use App\Services\Bills\Exceptions\InvalidBillTransition;
use App\Services\Bills\Exceptions\InvoiceAlreadyBilled;
use App\Services\Bills\Exceptions\NoActivePlan;
use App\Services\Bills\Exceptions\StampsExhausted;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Registro de facturas por empresa y control del saldo contratado.
 *
 * El saldo es de la empresa: lo compran sus usuarios Client y lo gasta
 * cualquier usuario de la empresa que pueda facturar (ownerFor).
 *
 * Flujo con el timbrado (lo conecta InvoiceBills):
 *   1. reserve($company, $invoiceId) → aparta una factura (pending) o lanza NoActivePlan / StampsExhausted.
 *   2. timbrar con el PAC              → FUERA de cualquier transacción de este servicio.
 *   3. markStamped(...)                → si el PAC timbró.
 *      markFailed($bill)               → si el PAC rechazó con certeza: libera la factura.
 *      (ambiguo: queda pending; lo cierra la conciliación)
 *   Más tarde: markCancelled()        → cancelación del CFDI; la factura NO se regresa.
 */
class BillService
{
    public function __construct(protected ContractedPlans $plans) {}

    /**
     * Dueño del saldo contra el que factura un usuario: su empresa.
     */
    public function ownerFor(User $actor): Company
    {
        return Company::query()->whereKey($actor->company_id)->sole();
    }

    /**
     * Registro de clientes: con $environment (test/live) es el saldo que
     * puede gastar una factura de ese ambiente (la prueba sólo en Test).
     */
    public function balanceFor(Company|int $company, ?string $environment = null): StampBalance
    {
        return StampBalance::fromPlans(
            $this->plans->activeFor($this->id($company), $environment),
            (int) config('bills.low_balance_percent', 20),
        );
    }

    /**
     * Aparta una factura del plan que corresponde y la registra en pending.
     * La transacción se confirma antes de volver: el PAC se llama después.
     *
     * Con $invoiceId es idempotente por factura:
     * - si ya hay un bill pending de esa factura, se reutiliza (no aparta otro);
     * - si ya hay uno stamped o cancelled, se rechaza (InvoiceAlreadyBilled);
     * - si solo hay failed, se aparta uno nuevo.
     *
     * @throws NoActivePlan si no hay paquete ni suscripción vigente
     * @throws StampsExhausted si los paquetes vigentes ya no tienen facturas
     * @throws InvoiceAlreadyBilled si la factura ya consumió su timbre
     */
    public function reserve(Company|int $company, ?int $invoiceId = null, ?int $issuedBy = null, ?string $environment = null): BillReservation
    {
        $companyId = $this->id($company);

        $bill = DB::transaction(function () use ($companyId, $invoiceId, $issuedBy, $environment) {
            // Serializa las reservas de la misma empresa para no gastar dos veces la última factura.
            Company::query()->whereKey($companyId)->lockForUpdate()->firstOrFail();

            if ($invoiceId !== null && ($existing = $this->reusableFor($companyId, $invoiceId)) !== null) {
                return $existing;
            }

            $plans = $this->plans->activeFor($companyId, $environment);
            $balance = StampBalance::fromPlans($plans, (int) config('bills.low_balance_percent', 20));

            if (! $balance->hasPlan) {
                throw new NoActivePlan($balance);
            }

            $plan = collect($plans)->first(fn (ContractedPlan $p) => $p->hasStamps());

            if ($plan === null) {
                throw new StampsExhausted($balance);
            }

            $bill = Bill::query()->create([
                'company_id' => $companyId,
                'issued_by' => $issuedBy,
                'invoice_id' => $invoiceId,
                'bill_status_id' => BillStatus::idFor(BillStatusKey::Pending),
            ]);

            if ($plan->kind === ContractedPlan::SUBSCRIPTION) {
                DB::table('bills_has_subscriptions')->insert(['bills_id' => $bill->id, 'subscriptions_id' => $plan->id]);
            } else {
                DB::table('bills_has_packages')->insert([
                    'bills_id' => $bill->id,
                    'packages_id' => $plan->packageId,
                    'clients_has_packages_id' => $plan->id,
                ]);
            }

            return $bill;
        });

        return new BillReservation($bill->fresh('status'), $this->balanceFor($companyId, $environment));
    }

    /**
     * Revisa, sin apartar nada, que la empresa pueda facturar. Para rechazar
     * antes de tocar el PAC; la reserva real la hace reserve().
     *
     * @throws NoActivePlan
     * @throws StampsExhausted
     */
    public function assertCanBill(Company|int $company, ?int $invoiceId = null, ?string $environment = null): void
    {
        $companyId = $this->id($company);

        if ($invoiceId !== null && $this->pendingFor($invoiceId) !== null) {
            return;
        }

        $balance = $this->balanceFor($companyId, $environment);

        if (! $balance->hasPlan) {
            throw new NoActivePlan($balance);
        }

        if (! $balance->canBill()) {
            throw new StampsExhausted($balance);
        }
    }

    public function pendingFor(int $invoiceId): ?Bill
    {
        return $this->latestFor($invoiceId, BillStatusKey::Pending);
    }

    public function stampedFor(int $invoiceId): ?Bill
    {
        return $this->latestFor($invoiceId, BillStatusKey::Stamped);
    }

    public function markStamped(Bill $bill, string $cfdiUuid, ?string $fileLocation = null, ?string $fileName = null): Bill
    {
        return $this->transition($bill, BillStatusKey::Stamped, [
            'cfdi' => $cfdiUuid,
            'file_location' => $fileLocation,
            'file_name' => $fileName === null ? null : mb_substr($fileName, 0, 45),
        ]);
    }

    public function markFailed(Bill $bill): Bill
    {
        return $this->transition($bill, BillStatusKey::Failed);
    }

    public function markCancelled(Bill $bill): Bill
    {
        return $this->transition($bill, BillStatusKey::Cancelled);
    }

    /**
     * Facturas registradas por la empresa. Por defecto solo las que consumen saldo
     * (pending, stamped, cancelled); con $includeFailed también las rechazadas.
     */
    public function countFor(Company|int $company, bool $includeFailed = false): int
    {
        return $this->historyFor($company, $includeFailed)->count();
    }

    public function historyFor(Company|int $company, bool $includeFailed = true): Builder
    {
        $query = Bill::query()
            ->forCompany($this->id($company))
            ->with(['status', 'packages', 'subscriptions.package', 'issuer:id,name', 'invoice:id,folio'])
            ->latest('id');

        if (! $includeFailed) {
            $query->whereIn('bill_status_id', BillStatus::idsFor(BillStatusKey::consuming()));
        }

        return $query;
    }

    /**
     * Bill que una nueva reserva de la factura debe reutilizar, bajo el lock de la empresa.
     */
    protected function reusableFor(int $companyId, int $invoiceId): ?Bill
    {
        $bills = Bill::query()
            ->where('company_id', $companyId)
            ->where('invoice_id', $invoiceId)
            ->whereIn('bill_status_id', BillStatus::idsFor([
                BillStatusKey::Pending->value,
                BillStatusKey::Stamped->value,
                BillStatusKey::Cancelled->value,
            ]))
            ->with('status')
            ->lockForUpdate()
            ->get();

        $used = $bills->first(fn (Bill $b) => $b->statusKey() !== BillStatusKey::Pending);

        if ($used !== null) {
            throw InvoiceAlreadyBilled::for($invoiceId, $used->statusKey());
        }

        return $bills->sortByDesc('id')->first();
    }

    protected function latestFor(int $invoiceId, BillStatusKey $status): ?Bill
    {
        return Bill::query()
            ->where('invoice_id', $invoiceId)
            ->where('bill_status_id', BillStatus::idFor($status))
            ->latest('id')
            ->first();
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    protected function transition(Bill $bill, BillStatusKey $to, array $attributes = []): Bill
    {
        return DB::transaction(function () use ($bill, $to, $attributes) {
            $locked = Bill::query()->whereKey($bill->id)->lockForUpdate()->firstOrFail();
            $from = $locked->statusKey();

            if ($from === null || ! $from->canTransitionTo($to)) {
                throw InvalidBillTransition::between($from, $to);
            }

            $locked->fill($attributes + ['bill_status_id' => BillStatus::idFor($to)])->save();

            return $locked->fresh('status');
        });
    }

    protected function id(Company|int $company): int
    {
        return $company instanceof Company ? (int) $company->getKey() : $company;
    }
}
