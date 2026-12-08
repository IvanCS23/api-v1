<?php

namespace Tests\Concerns;

use App\Enums\ClientPackageStatus;
use App\Enums\OrderKind;
use App\Enums\OrderStatus;
use App\Enums\SubscriptionStatusCode;
use App\Models\ClientPackage;
use App\Models\Company;
use App\Models\Order;
use App\Models\Package;
use App\Models\PackageType;
use App\Models\Subscription;
use App\Models\SubscriptionStatus;
use App\Models\User;
use App\Services\Subscriptions\BillingCalendar;
use Carbon\CarbonImmutable;

/**
 * Helpers de prueba para dar planes a una empresa.
 *
 * Único lugar de los tests que conoce las tablas de FAC-20. Crea los
 * registros igual que el flujo real: la compra la hace un usuario Client de
 * la empresa; el paquete queda como lo deja MercadoPagoWebhookService al
 * aprobarse el pago y la suscripción como la activa SubscriptionService.
 * Las fechas salen de BillingCalendar (día de México), como las compara
 * ContractedPlans.
 */
trait CreatesContractedPlans
{
    /** Usuario Client (el que compra) de una empresa nueva o de la dada. */
    protected function makeClient(?Company $company = null): User
    {
        return User::factory()->client()->create($company === null ? [] : ['company_id' => $company->id]);
    }

    /**
     * @return int id de clients_has_packages
     */
    protected function givePackage(User $client, int $stamps, string $expiresAt = '+1 year', ?string $startedAt = null): int
    {
        $package = $this->packageWithStamps($stamps);
        $order = Order::create([
            'user_id' => $client->id,
            'company_id' => $client->company_id,
            'package_id' => $package->id,
            'kind' => OrderKind::Package,
            'status' => OrderStatus::Paid,
            'amount' => $package->price,
            'currency' => $package->currency,
            'paid_at' => now(),
        ]);

        return ClientPackage::create([
            'user_id' => $client->id,
            'company_id' => $client->company_id,
            'package_id' => $package->id,
            'order_id' => $order->id,
            'status' => ClientPackageStatus::Active,
            'stamps_total' => $stamps,
            'start_date' => $this->planDay($startedAt ?? 'today'),
            'end_date' => $this->planDay($expiresAt),
        ])->id;
    }

    /**
     * Premium activa. Sin autorrenovación por defecto, para que vencer
     * '-1 day' sea exacto (con ella hay días de gracia).
     *
     * @return int id de subscriptions
     */
    protected function giveSubscription(User $client, string $endsAt = '+1 year', bool $autoRenew = false): int
    {
        return Subscription::create([
            'user_id' => $client->id,
            'company_id' => $client->company_id,
            'package_id' => Package::query()->where('code', 'premium')->value('id'),
            'subscription_status_id' => SubscriptionStatus::idFor(SubscriptionStatusCode::Active),
            'start_date' => $this->planDay('-1 day'),
            'end_date' => $this->planDay($endsAt),
            'auto_renew' => $autoRenew,
        ])->id;
    }

    /** Básico (10) y Empresario (50) del catálogo; otro tamaño, un paquete de prueba. */
    private function packageWithStamps(int $stamps): Package
    {
        $code = match ($stamps) {
            10 => 'basico',
            50 => 'empresario',
            default => null,
        };

        if ($code !== null) {
            return Package::query()->where('code', $code)->sole();
        }

        return Package::create([
            'package_type_id' => PackageType::query()->where('code', 'package')->value('id'),
            'code' => 'prueba-'.$stamps.'-'.uniqid(),
            'name' => "Prueba {$stamps}",
            'stamps' => $stamps,
            'price' => 1,
            'currency' => 'MXN',
            'plan' => 'paquete',
            'validity_months' => 12,
            'is_active' => true,
        ]);
    }

    private function planDay(string $modifier): string
    {
        /** @var CarbonImmutable $today */
        $today = app(BillingCalendar::class)->today();

        return $today->modify($modifier)->toDateString();
    }
}
