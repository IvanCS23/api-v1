<?php

namespace App\Services\Subscriptions;

use App\Models\Package;
use App\Models\User;
use App\Services\Bills\BillService;
use App\Services\Bills\Data\ContractedPlan;
use App\Support\Billing\PacEnvironment;

/**
 * Resumen del saldo de timbres para GET /api/billing/me.
 *
 * FAC-21: delega en BillService, la única fuente del saldo. El saldo es de
 * la empresa del usuario y lo consumido se cuenta en bills;
 * clients_has_packages.stamps_used ya no se escribe ni se lee (la columna se
 * conserva). Ya no hay consume(): el timbre se aparta al emitir
 * (InvoiceBills::reserve).
 *
 * - Con la suscripción anual vigente, los timbres son ilimitados.
 * - Sin ella, se listan los paquetes vigentes con facturas disponibles,
 *   primero el que vence antes. La prueba suma al saldo de Test, pero no es
 *   un plan comprado y no se lista.
 */
class StampBalanceService
{
    public function __construct(private readonly BillService $bills) {}

    /**
     * @return array{unlimited: bool, available: int|null, subscription_ends_on: string|null, packages: list<array{id: int, package: string, remaining: int, total: int, end_date: string}>}
     */
    public function summary(User $user): array
    {
        $owner = $this->bills->ownerFor($user);
        $balance = $this->bills->balanceFor($owner, PacEnvironment::forCompany($owner->id));

        $subscription = collect($balance->plans)->first(fn (ContractedPlan $p): bool => $p->kind === ContractedPlan::SUBSCRIPTION);
        $packages = collect($balance->plans)
            ->filter(fn (ContractedPlan $p): bool => $p->kind === ContractedPlan::PACKAGE && ! $p->trial && $p->remaining() > 0)
            ->values();
        $names = Package::query()->whereIn('id', $packages->pluck('packageId'))->pluck('name', 'id');

        return [
            'unlimited' => $balance->unlimited,
            'available' => $balance->unlimited ? null : (int) $balance->remaining,
            'subscription_ends_on' => $subscription?->expiresAt?->toDateString(),
            'packages' => $packages->map(fn (ContractedPlan $p): array => [
                'id' => $p->id,
                'package' => (string) ($names[$p->packageId] ?? ''),
                'remaining' => (int) $p->remaining(),
                'total' => (int) $p->total,
                'end_date' => (string) $p->expiresAt?->toDateString(),
            ])->all(),
        ];
    }
}
