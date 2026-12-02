<?php

use App\Enums\ClientPackageStatus;
use App\Enums\OrderKind;
use App\Enums\OrderStatus;
use App\Enums\SubscriptionStatusCode;
use App\Exceptions\BillingException;
use App\Models\ClientPackage;
use App\Models\Order;
use App\Models\Package;
use App\Models\Subscription;
use App\Models\SubscriptionStatus;
use App\Models\User;
use App\Services\Subscriptions\StampBalanceService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

/*
 * "Hoy" es el 1 de diciembre de 2026 al mediodía en México (misma fecha en
 * UTC). El catálogo (Básico, Empresario, Premium) lo inserta la migración.
 */
beforeEach(function () {
    test()->travelTo(CarbonImmutable::parse('2026-12-01 12:00:00', 'America/Mexico_City'));
});

function stampBalancePackage(User $user, string $code, int $total, int $used, string $start, string $end, ClientPackageStatus $status = ClientPackageStatus::Active): ClientPackage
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
        'stamps_used' => $used,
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

function stampBalanceReason(callable $callback): ?string
{
    try {
        $callback();
    } catch (BillingException $e) {
        return $e->reason;
    }

    return null;
}

test('el saldo suma los paquetes vigentes', function () {
    $user = User::factory()->client()->create();
    stampBalancePackage($user, 'basico', 10, 3, '2026-06-01', '2027-05-31');
    stampBalancePackage($user, 'empresario', 50, 0, '2026-11-01', '2027-10-31');
    // De otro usuario: no cuenta.
    stampBalancePackage(User::factory()->client()->create(), 'empresario', 50, 0, '2026-11-01', '2027-10-31');

    $summary = app(StampBalanceService::class)->summary($user);

    expect($summary['unlimited'])->toBeFalse()
        ->and($summary['available'])->toBe(57)
        ->and($summary['subscription_ends_on'])->toBeNull()
        ->and(array_column($summary['packages'], 'package'))->toBe(['Básico', 'Empresario'])
        ->and(array_column($summary['packages'], 'remaining'))->toBe([7, 50]);
});

test('con Premium vigente el saldo es ilimitado y consumir no descuenta paquetes', function () {
    $user = User::factory()->client()->create();
    stampBalancePremium($user, '2026-06-01', '2027-05-31');
    $package = stampBalancePackage($user, 'basico', 10, 0, '2026-06-01', '2027-05-31');

    $summary = app(StampBalanceService::class)->summary($user);
    app(StampBalanceService::class)->consume($user, 25);

    expect($summary['unlimited'])->toBeTrue()
        ->and($summary['available'])->toBeNull()
        ->and($summary['subscription_ends_on'])->toBe('2027-05-31')
        ->and($package->fresh()->stamps_used)->toBe(0);
});

test('una Premium sin autorrenovación deja de ser ilimitada al día siguiente de end_date', function () {
    $user = User::factory()->client()->create();
    stampBalancePremium($user, '2025-12-01', '2026-11-30', autoRenew: false);

    expect(app(StampBalanceService::class)->summary($user)['unlimited'])->toBeFalse()
        ->and(stampBalanceReason(fn () => app(StampBalanceService::class)->consume($user)))->toBe('insufficient_stamps');
});

test('una Premium sin autorrenovación es ilimitada hasta su end_date inclusive', function () {
    $user = User::factory()->client()->create();
    stampBalancePremium($user, '2025-12-02', '2026-12-01', autoRenew: false);

    expect(app(StampBalanceService::class)->summary($user)['unlimited'])->toBeTrue();
});

test('con autorrenovación la Premium sigue ilimitada los 3 días de gracia', function (string $endDate, bool $unlimited) {
    // Hoy es 2026-12-01: end_date 11-30 es el día 1 de gracia; 11-28, el 3.
    $user = User::factory()->client()->create();
    $package = stampBalancePackage($user, 'basico', 10, 0, '2026-06-01', '2027-05-31');
    stampBalancePremium($user, '2025-12-01', $endDate);

    $summary = app(StampBalanceService::class)->summary($user);

    expect($summary['unlimited'])->toBe($unlimited)
        ->and($summary['available'])->toBe($unlimited ? null : 10);

    app(StampBalanceService::class)->consume($user);
    expect($package->fresh()->stamps_used)->toBe($unlimited ? 0 : 1);
})->with([
    'día 1 de gracia' => ['2026-11-30', true],
    'día 2 de gracia' => ['2026-11-29', true],
    'día 3 de gracia' => ['2026-11-28', true],
    'día 4: ya no' => ['2026-11-27', false],
]);

test('consume primero el paquete que vence antes', function () {
    $user = User::factory()->client()->create();
    $later = stampBalancePackage($user, 'empresario', 50, 0, '2026-11-01', '2027-10-31');
    $sooner = stampBalancePackage($user, 'basico', 10, 0, '2026-02-01', '2027-01-31');

    app(StampBalanceService::class)->consume($user);

    expect($sooner->fresh()->stamps_used)->toBe(1)
        ->and($later->fresh()->stamps_used)->toBe(0);
});

test('reparte el consumo entre paquetes cuando el primero no alcanza', function () {
    $user = User::factory()->client()->create();
    $sooner = stampBalancePackage($user, 'basico', 10, 8, '2026-02-01', '2027-01-31');
    $later = stampBalancePackage($user, 'empresario', 50, 0, '2026-11-01', '2027-10-31');

    app(StampBalanceService::class)->consume($user, 5);

    expect($sooner->fresh()->stamps_used)->toBe(10)
        ->and($later->fresh()->stamps_used)->toBe(3)
        ->and(app(StampBalanceService::class)->summary($user)['available'])->toBe(47);
});

test('si el saldo no alcanza no descuenta nada', function () {
    $user = User::factory()->client()->create();
    $first = stampBalancePackage($user, 'basico', 10, 8, '2026-02-01', '2027-01-31');
    $second = stampBalancePackage($user, 'basico', 10, 9, '2026-03-01', '2027-02-28');

    expect(stampBalanceReason(fn () => app(StampBalanceService::class)->consume($user, 4)))->toBe('insufficient_stamps')
        ->and($first->fresh()->stamps_used)->toBe(8)
        ->and($second->fresh()->stamps_used)->toBe(9);
});

test('ignora paquetes vencidos aunque su status siga en active', function () {
    $user = User::factory()->client()->create();
    $expired = stampBalancePackage($user, 'empresario', 50, 0, '2025-11-30', '2026-11-30');
    $future = stampBalancePackage($user, 'basico', 10, 0, '2026-12-02', '2027-12-01');
    $markedExpired = stampBalancePackage($user, 'basico', 10, 0, '2026-06-01', '2027-05-31', ClientPackageStatus::Expired);

    $summary = app(StampBalanceService::class)->summary($user);

    expect($expired->fresh()->status)->toBe(ClientPackageStatus::Active)
        ->and($summary['available'])->toBe(0)
        ->and($summary['packages'])->toBe([])
        ->and(stampBalanceReason(fn () => app(StampBalanceService::class)->consume($user)))->toBe('insufficient_stamps')
        ->and($expired->fresh()->stamps_used)->toBe(0)
        ->and($future->fresh()->stamps_used)->toBe(0)
        ->and($markedExpired->fresh()->stamps_used)->toBe(0);
});

test('un paquete que vence hoy todavía cuenta', function () {
    $user = User::factory()->client()->create();
    stampBalancePackage($user, 'basico', 10, 0, '2025-12-02', '2026-12-01');

    expect(app(StampBalanceService::class)->summary($user)['available'])->toBe(10);
});

test('consumir cero o menos no hace nada', function () {
    $user = User::factory()->client()->create();

    app(StampBalanceService::class)->consume($user, 0);

    expect(ClientPackage::query()->count())->toBe(0);
});
