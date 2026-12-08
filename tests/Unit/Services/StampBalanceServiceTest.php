<?php

use App\Enums\ClientPackageStatus;
use App\Enums\OrderKind;
use App\Enums\OrderStatus;
use App\Enums\SubscriptionStatusCode;
use App\Models\ClientPackage;
use App\Models\Order;
use App\Models\Package;
use App\Models\Subscription;
use App\Models\SubscriptionStatus;
use App\Models\User;
use App\Services\Bills\BillService;
use App\Services\Subscriptions\StampBalanceService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

/*
 * "Hoy" es el 1 de diciembre de 2026 al mediodía en México (misma fecha en
 * UTC). El catálogo (Básico, Empresario, Premium) lo inserta la migración.
 *
 * FAC-21: summary() delega en BillService. El saldo es de la empresa y lo
 * consumido son bills (aquí, reservas de BillService), no stamps_used.
 */
beforeEach(function () {
    test()->travelTo(CarbonImmutable::parse('2026-12-01 12:00:00', 'America/Mexico_City'));
});

function stampBalancePackage(User $user, string $code, int $total, string $start, string $end, ClientPackageStatus $status = ClientPackageStatus::Active): ClientPackage
{
    $package = Package::query()->where('code', $code)->sole();
    $order = Order::create([
        'user_id' => $user->id,
        'company_id' => $user->company_id,
        'package_id' => $package->id,
        'kind' => OrderKind::Package,
        'status' => OrderStatus::Paid,
        'amount' => $package->price,
        'currency' => 'MXN',
        'paid_at' => now(),
    ]);

    return ClientPackage::create([
        'user_id' => $user->id,
        'company_id' => $user->company_id,
        'package_id' => $package->id,
        'order_id' => $order->id,
        'status' => $status,
        'stamps_total' => $total,
        'start_date' => $start,
        'end_date' => $end,
    ]);
}

function stampBalancePremium(User $user, string $start, string $end, bool $autoRenew = true): Subscription
{
    return Subscription::create([
        'user_id' => $user->id,
        'company_id' => $user->company_id,
        'package_id' => Package::query()->where('code', 'premium')->value('id'),
        'subscription_status_id' => SubscriptionStatus::idFor(SubscriptionStatusCode::Active),
        'start_date' => $start,
        'end_date' => $end,
        'auto_renew' => $autoRenew,
    ]);
}

/** Factura $count veces contra el saldo de la empresa del usuario. */
function stampBalanceBill(User $user, int $count): void
{
    for ($i = 0; $i < $count; $i++) {
        app(BillService::class)->reserve($user->company_id);
    }
}

test('el saldo suma los paquetes vigentes de la empresa', function () {
    $user = User::factory()->client()->create();
    stampBalancePackage($user, 'basico', 10, '2026-06-01', '2027-05-31');
    stampBalancePackage($user, 'empresario', 50, '2026-11-01', '2027-10-31');
    // De otra empresa: no cuenta.
    stampBalancePackage(User::factory()->client()->create(), 'empresario', 50, '2026-11-01', '2027-10-31');
    stampBalanceBill($user, 3);

    $summary = app(StampBalanceService::class)->summary($user);

    expect($summary['unlimited'])->toBeFalse()
        ->and($summary['available'])->toBe(57)
        ->and($summary['subscription_ends_on'])->toBeNull()
        ->and(array_column($summary['packages'], 'package'))->toBe(['Básico', 'Empresario'])
        ->and(array_column($summary['packages'], 'remaining'))->toBe([7, 50]);
});

test('el saldo es de la empresa: incluye lo que compró otro Client de la misma empresa', function () {
    $user = User::factory()->client()->create();
    $other = User::factory()->client()->create(['company_id' => $user->company_id]);
    stampBalancePackage($other, 'basico', 10, '2026-06-01', '2027-05-31');

    expect(app(StampBalanceService::class)->summary($user)['available'])->toBe(10);
});

test('con Premium vigente el saldo es ilimitado y facturar no descuenta paquetes', function () {
    $user = User::factory()->client()->create();
    stampBalancePremium($user, '2026-06-01', '2027-05-31');
    stampBalancePackage($user, 'basico', 10, '2026-06-01', '2027-05-31');
    stampBalanceBill($user, 25);

    $summary = app(StampBalanceService::class)->summary($user);

    expect($summary['unlimited'])->toBeTrue()
        ->and($summary['available'])->toBeNull()
        ->and($summary['subscription_ends_on'])->toBe('2027-05-31')
        ->and(array_column($summary['packages'], 'remaining'))->toBe([10]);
});

test('una Premium sin autorrenovación deja de ser ilimitada al día siguiente de end_date', function () {
    $user = User::factory()->client()->create();
    stampBalancePremium($user, '2025-12-01', '2026-11-30', autoRenew: false);

    expect(app(StampBalanceService::class)->summary($user)['unlimited'])->toBeFalse()
        ->and(app(StampBalanceService::class)->summary($user)['available'])->toBe(0);
});

test('una Premium sin autorrenovación es ilimitada hasta su end_date inclusive', function () {
    $user = User::factory()->client()->create();
    stampBalancePremium($user, '2025-12-02', '2026-12-01', autoRenew: false);

    expect(app(StampBalanceService::class)->summary($user)['unlimited'])->toBeTrue();
});

test('con autorrenovación la Premium sigue ilimitada los 3 días de gracia', function (string $endDate, bool $unlimited) {
    // Hoy es 2026-12-01: end_date 11-30 es el día 1 de gracia; 11-28, el 3.
    $user = User::factory()->client()->create();
    stampBalancePackage($user, 'basico', 10, '2026-06-01', '2027-05-31');
    stampBalancePremium($user, '2025-12-01', $endDate);
    stampBalanceBill($user, 1);

    $summary = app(StampBalanceService::class)->summary($user);

    expect($summary['unlimited'])->toBe($unlimited)
        ->and($summary['available'])->toBe($unlimited ? null : 9);
})->with([
    'día 1 de gracia' => ['2026-11-30', true],
    'día 2 de gracia' => ['2026-11-29', true],
    'día 3 de gracia' => ['2026-11-28', true],
    'día 4: ya no' => ['2026-11-27', false],
]);

test('se factura primero contra el paquete que vence antes', function () {
    $user = User::factory()->client()->create();
    stampBalancePackage($user, 'empresario', 50, '2026-11-01', '2027-10-31');
    stampBalancePackage($user, 'basico', 10, '2026-02-01', '2027-01-31');
    stampBalanceBill($user, 1);

    $summary = app(StampBalanceService::class)->summary($user);

    expect(array_column($summary['packages'], 'package'))->toBe(['Básico', 'Empresario'])
        ->and(array_column($summary['packages'], 'remaining'))->toBe([9, 50]);
});

test('al terminarse el primer paquete se sigue con el siguiente y el agotado deja de listarse', function () {
    $user = User::factory()->client()->create();
    stampBalancePackage($user, 'basico', 10, '2026-02-01', '2027-01-31');
    stampBalancePackage($user, 'empresario', 50, '2026-11-01', '2027-10-31');
    stampBalanceBill($user, 13);

    $summary = app(StampBalanceService::class)->summary($user);

    expect(array_column($summary['packages'], 'package'))->toBe(['Empresario'])
        ->and(array_column($summary['packages'], 'remaining'))->toBe([47])
        ->and($summary['available'])->toBe(47);
});

test('ignora paquetes vencidos aunque su status siga en active', function () {
    $user = User::factory()->client()->create();
    $expired = stampBalancePackage($user, 'empresario', 50, '2025-11-30', '2026-11-30');
    stampBalancePackage($user, 'basico', 10, '2026-12-02', '2027-12-01');
    stampBalancePackage($user, 'basico', 10, '2026-06-01', '2027-05-31', ClientPackageStatus::Expired);

    $summary = app(StampBalanceService::class)->summary($user);

    expect($expired->fresh()->status)->toBe(ClientPackageStatus::Active)
        ->and($summary['available'])->toBe(0)
        ->and($summary['packages'])->toBe([]);
});

test('un paquete que vence hoy todavía cuenta', function () {
    $user = User::factory()->client()->create();
    stampBalancePackage($user, 'basico', 10, '2025-12-02', '2026-12-01');

    expect(app(StampBalanceService::class)->summary($user)['available'])->toBe(10);
});
