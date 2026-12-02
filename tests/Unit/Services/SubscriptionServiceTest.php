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
use App\Services\Subscriptions\SubscriptionService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

/*
 * "Hoy" es el 1 de diciembre de 2026 en México. Mercado Pago está simulado
 * con Http::fake (ninguna petición sale a la red).
 */
beforeEach(function () {
    test()->travelTo(CarbonImmutable::parse('2026-12-01 12:00:00', 'America/Mexico_City'));
    config([
        'services.mercadopago.access_token' => 'TEST-token',
        'services.mercadopago.base_url' => 'https://api.mercadopago.com',
    ]);
    Http::preventStrayRequests();
});

function subscriptionSvcPremium(User $user, array $attributes = []): Subscription
{
    return Subscription::create(array_merge([
        'user_id' => $user->id,
        'company_id' => $user->company_id,
        'package_id' => Package::query()->where('code', 'premium')->value('id'),
        'subscription_status_id' => SubscriptionStatus::idFor(SubscriptionStatusCode::Active),
        'start_date' => '2025-12-09',
        'end_date' => '2026-12-08',
        'auto_renew' => true,
        'mp_preapproval_id' => 'pre-1',
    ], $attributes));
}

function subscriptionSvcPackage(User $user, string $end): ClientPackage
{
    $package = Package::query()->where('code', 'basico')->sole();
    $order = Order::create([
        'user_id' => $user->id,
        'company_id' => $user->company_id,
        'package_id' => $package->id,
        'kind' => OrderKind::Package,
        'status' => OrderStatus::Paid,
        'amount' => $package->price,
        'currency' => 'MXN',
    ]);

    return ClientPackage::create([
        'user_id' => $user->id,
        'company_id' => $user->company_id,
        'package_id' => $package->id,
        'order_id' => $order->id,
        'status' => ClientPackageStatus::Active,
        'stamps_total' => 10,
        'start_date' => CarbonImmutable::parse($end)->subYear()->addDay()->toDateString(),
        'end_date' => $end,
    ]);
}

function subscriptionSvcReason(callable $callback): ?string
{
    try {
        $callback();
    } catch (BillingException $e) {
        return $e->reason;
    }

    return null;
}

function subscriptionSvcFakePreapproval(): void
{
    Http::fake(['https://api.mercadopago.com/preapproval/*' => Http::response(['id' => 'pre-1', 'status' => 'ok'])]);
}

// --- autorrenovación ------------------------------------------------------

test('desactivar la autorrenovación el día límite (7 días antes) pausa el preapproval', function () {
    subscriptionSvcFakePreapproval();
    $user = User::factory()->client()->create();
    $subscription = subscriptionSvcPremium($user, ['end_date' => '2026-12-08']);

    $updated = app(SubscriptionService::class)->setAutoRenew($user, false);

    expect($updated->auto_renew)->toBeFalse()
        ->and($updated->auto_renew_changed_at)->not->toBeNull()
        ->and($updated->hasStatus(SubscriptionStatusCode::Active))->toBeTrue()
        ->and($subscription->fresh()->auto_renew)->toBeFalse();

    Http::assertSentCount(1);
    Http::assertSent(fn (HttpRequest $request): bool => $request->method() === 'PUT'
        && $request->url() === 'https://api.mercadopago.com/preapproval/pre-1'
        && $request->data() === ['status' => 'paused']
        && $request->hasHeader('Authorization', 'Bearer TEST-token'));
});

test('un día después del límite ya no se puede desactivar ni se llama a Mercado Pago', function () {
    subscriptionSvcFakePreapproval();
    $user = User::factory()->client()->create();
    $subscription = subscriptionSvcPremium($user, ['end_date' => '2026-12-07']);

    expect(subscriptionSvcReason(fn () => app(SubscriptionService::class)->setAutoRenew($user, false)))->toBe('auto_renew_deadline_passed')
        ->and($subscription->fresh()->auto_renew)->toBeTrue()
        ->and($subscription->fresh()->auto_renew_changed_at)->toBeNull();

    Http::assertNothingSent();
});

test('reactivar la autorrenovación autoriza el preapproval, incluso pasado el límite', function () {
    subscriptionSvcFakePreapproval();
    $user = User::factory()->client()->create();
    subscriptionSvcPremium($user, ['end_date' => '2026-12-03', 'auto_renew' => false]);

    $updated = app(SubscriptionService::class)->setAutoRenew($user, true);

    expect($updated->auto_renew)->toBeTrue();
    Http::assertSent(fn (HttpRequest $request): bool => $request->method() === 'PUT'
        && $request->url() === 'https://api.mercadopago.com/preapproval/pre-1'
        && $request->data() === ['status' => 'authorized']);
});

test('pedir el mismo valor no llama a Mercado Pago', function () {
    subscriptionSvcFakePreapproval();
    $user = User::factory()->client()->create();
    subscriptionSvcPremium($user);

    expect(app(SubscriptionService::class)->setAutoRenew($user, true)->auto_renew)->toBeTrue();
    Http::assertNothingSent();
});

test('si Mercado Pago falla la autorrenovación no cambia', function () {
    Http::fake(['https://api.mercadopago.com/preapproval/*' => Http::response(['message' => 'error'], 500)]);
    $user = User::factory()->client()->create();
    $subscription = subscriptionSvcPremium($user);

    expect(subscriptionSvcReason(fn () => app(SubscriptionService::class)->setAutoRenew($user, false)))->toBe('payment_provider_error')
        ->and($subscription->fresh()->auto_renew)->toBeTrue();
});

test('sin suscripción activa responde subscription_not_found', function () {
    $user = User::factory()->client()->create();
    subscriptionSvcPremium($user, ['subscription_status_id' => SubscriptionStatus::idFor(SubscriptionStatusCode::Pending)]);

    expect(subscriptionSvcReason(fn () => app(SubscriptionService::class)->setAutoRenew($user, false)))->toBe('subscription_not_found')
        ->and(subscriptionSvcReason(fn () => app(SubscriptionService::class)->setAutoRenew(User::factory()->client()->create(), false)))->toBe('subscription_not_found');
});

// --- vencimientos ---------------------------------------------------------

test('expireDue vence los paquetes que terminaron ayer o antes', function () {
    $user = User::factory()->client()->create();
    $yesterday = subscriptionSvcPackage($user, '2026-11-30');
    $today = subscriptionSvcPackage($user, '2026-12-01');
    $future = subscriptionSvcPackage($user, '2027-06-30');

    $result = app(SubscriptionService::class)->expireDue();

    expect($result['packages'])->toBe(1)
        ->and($yesterday->fresh()->status)->toBe(ClientPackageStatus::Expired)
        ->and($today->fresh()->status)->toBe(ClientPackageStatus::Active)
        ->and($future->fresh()->status)->toBe(ClientPackageStatus::Active);
});

test('expireDue vence sin gracia las suscripciones sin autorrenovación', function () {
    $ended = subscriptionSvcPremium(User::factory()->client()->create(), ['end_date' => '2026-11-30', 'auto_renew' => false, 'mp_preapproval_id' => 'pre-a']);
    $endsToday = subscriptionSvcPremium(User::factory()->client()->create(), ['end_date' => '2026-12-01', 'auto_renew' => false, 'mp_preapproval_id' => 'pre-b']);

    $result = app(SubscriptionService::class)->expireDue();

    expect($result['subscriptions'])->toBe(1)
        ->and($ended->fresh()->hasStatus(SubscriptionStatusCode::Expired))->toBeTrue()
        ->and($endsToday->fresh()->hasStatus(SubscriptionStatusCode::Active))->toBeTrue();
});

test('expireDue da 3 días de gracia a las suscripciones con autorrenovación', function () {
    $withinGrace = subscriptionSvcPremium(User::factory()->client()->create(), ['end_date' => '2026-11-28', 'mp_preapproval_id' => 'pre-a']);
    $graceOver = subscriptionSvcPremium(User::factory()->client()->create(), ['end_date' => '2026-11-27', 'mp_preapproval_id' => 'pre-b']);
    $pending = subscriptionSvcPremium(User::factory()->client()->create(), [
        'subscription_status_id' => SubscriptionStatus::idFor(SubscriptionStatusCode::Pending),
        'end_date' => '2025-01-01',
        'mp_preapproval_id' => 'pre-c',
    ]);

    $result = app(SubscriptionService::class)->expireDue();

    expect($result['subscriptions'])->toBe(1)
        ->and($withinGrace->fresh()->hasStatus(SubscriptionStatusCode::Active))->toBeTrue()
        ->and($graceOver->fresh()->hasStatus(SubscriptionStatusCode::Expired))->toBeTrue()
        ->and($pending->fresh()->hasStatus(SubscriptionStatusCode::Pending))->toBeTrue();
});

test('el comando billing:expire usa expireDue', function () {
    subscriptionSvcPackage(User::factory()->client()->create(), '2026-11-30');

    test()->artisan('billing:expire')
        ->expectsOutput('Paquetes vencidos: 1. Suscripciones vencidas: 0.')
        ->assertSuccessful();
});
