<?php

use App\Enums\ClientPackageStatus;
use App\Enums\OrderKind;
use App\Enums\OrderStatus;
use App\Enums\PaymentStatusKey;
use App\Enums\PaymentTypeKey;
use App\Enums\SubscriptionStatusCode;
use App\Models\ClientPackage;
use App\Models\Order;
use App\Models\OrderPayment;
use App\Models\Package;
use App\Models\Subscription;
use App\Models\SubscriptionStatus;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\postJson;

/*
 * POST /api/webhooks/mercadopago con firma real (HMAC con el secreto de
 * prueba). La API de Mercado Pago está simulada con Http::fake.
 */
beforeEach(function () {
    test()->travelTo(CarbonImmutable::parse('2026-12-01 12:00:00', 'America/Mexico_City'));
    config([
        'services.mercadopago.access_token' => 'TEST-token',
        'services.mercadopago.webhook_secret' => 'secreto-webhook',
        'services.mercadopago.base_url' => 'https://api.mercadopago.com',
    ]);
});

// Regla de negocio en todas las pruebas de este archivo: una empresa nunca
// queda con dos suscripciones activas (y por lo tanto tampoco un usuario).
afterEach(function () {
    $activePerCompany = Subscription::query()
        ->where('subscription_status_id', SubscriptionStatus::idFor(SubscriptionStatusCode::Active))
        ->pluck('company_id')
        ->countBy();

    expect($activePerCompany->filter(fn (int $total): bool => $total > 1)->all())->toBe([]);
});

function mpWebhookSend(string $type, string $dataId, string $secret = 'secreto-webhook')
{
    $requestId = 'req-'.$type.'-'.$dataId;
    $ts = '1764612000';
    $id = ctype_alnum($dataId) ? strtolower($dataId) : $dataId;
    $signature = hash_hmac('sha256', "id:{$id};request-id:{$requestId};ts:{$ts};", $secret);

    return postJson(
        '/api/webhooks/mercadopago?'.http_build_query(['data.id' => $dataId, 'type' => $type]),
        ['action' => "{$type}.updated", 'type' => $type, 'data' => ['id' => $dataId]],
        ['x-signature' => "ts={$ts},v1={$signature}", 'x-request-id' => $requestId],
    );
}

function mpWebhookOrder(User $user, string $code = 'basico', array $attributes = []): Order
{
    $package = Package::query()->where('code', $code)->sole();

    return Order::create(array_merge([
        'user_id' => $user->id,
        'company_id' => $user->company_id,
        'package_id' => $package->id,
        'kind' => OrderKind::Package,
        'status' => OrderStatus::Pending,
        'amount' => $package->price,
        'currency' => 'MXN',
        'mp_preference_id' => 'pref-1',
    ], $attributes));
}

function mpWebhookFakePayment(array $payment): void
{
    Http::fake(['https://api.mercadopago.com/v1/payments/*' => Http::response(array_merge([
        'id' => 999001,
        'status' => 'approved',
        'payment_type_id' => 'credit_card',
        'transaction_amount' => 50,
        'currency_id' => 'MXN',
    ], $payment))]);
}

/**
 * GET /v1/payments/{id} que el webhook consulta en los cobros de Premium:
 * pago con tarjeta aprobado por el precio del plan, con el id de la URL.
 */
function mpWebhookFakeChargePayments(array $payment = []): void
{
    Http::fake(['https://api.mercadopago.com/v1/payments/*' => fn (HttpRequest $request) => Http::response(array_merge([
        'id' => (int) basename((string) parse_url($request->url(), PHP_URL_PATH)),
        'status' => 'approved',
        'payment_type_id' => 'credit_card',
        'transaction_amount' => 1500,
        'currency_id' => 'MXN',
        'authorization_code' => 'AUTH01',
        'card' => ['last_four_digits' => '3704', 'cardholder' => ['name' => 'APRO']],
    ], $payment))]);
}

/** Suscripción Premium con su orden; pendiente (primer cobro) por omisión. */
function mpWebhookSubscription(User $user, array $attributes = [], OrderStatus $orderStatus = OrderStatus::Pending): Subscription
{
    $order = mpWebhookOrder($user, 'premium', [
        'kind' => OrderKind::Subscription,
        'status' => $orderStatus,
        'mp_preference_id' => null,
        'mp_preapproval_id' => 'pre-1',
    ]);

    return Subscription::create(array_merge([
        'user_id' => $user->id,
        'company_id' => $user->company_id,
        'package_id' => $order->package_id,
        'subscription_status_id' => SubscriptionStatus::idFor(SubscriptionStatusCode::Pending),
        'order_id' => $order->id,
        'auto_renew' => true,
        'mp_preapproval_id' => 'pre-1',
    ], $attributes));
}

function mpWebhookFakeCharge(string $paymentId, array $charge = []): void
{
    Http::fake(['https://api.mercadopago.com/authorized_payments/*' => Http::response(array_merge([
        'id' => 7001,
        'preapproval_id' => 'pre-1',
        'transaction_amount' => 1500,
        'currency_id' => 'MXN',
        'payment' => ['id' => $paymentId, 'status' => 'approved'],
    ], $charge))]);
    mpWebhookFakeChargePayments();
}

// --- firma ----------------------------------------------------------------

test('una firma inválida responde 401 y no consulta a Mercado Pago', function () {
    Http::fake();
    $order = mpWebhookOrder(User::factory()->client()->create());

    mpWebhookSend('payment', '999001', 'otro-secreto')->assertUnauthorized()->assertExactJson(['message' => 'Firma inválida.']);
    postJson('/api/webhooks/mercadopago?data.id=999001&type=payment', ['type' => 'payment', 'data' => ['id' => '999001']])->assertUnauthorized();

    Http::assertNothingSent();
    expect($order->fresh()->status)->toBe(OrderStatus::Pending);
});

test('sin secreto configurado todo webhook responde 401', function () {
    config(['services.mercadopago.webhook_secret' => null]);
    Http::fake();

    mpWebhookSend('payment', '999001', '')->assertUnauthorized();
    Http::assertNothingSent();
});

test('un tema que no se usa responde 200 sin consultar nada', function () {
    Http::fake();

    mpWebhookSend('merchant_order', '123')->assertOk()->assertExactJson(['received' => true]);
    Http::assertNothingSent();
});

// --- pago único (Checkout Pro) --------------------------------------------

test('un payment approved activa el paquete por un año', function () {
    $client = User::factory()->client()->create();
    $order = mpWebhookOrder($client);
    mpWebhookFakePayment(['external_reference' => "order:{$order->id}"]);

    mpWebhookSend('payment', '999001')->assertOk();

    $order->refresh();
    $package = ClientPackage::query()->sole();

    expect($order->status)->toBe(OrderStatus::Paid)
        ->and($order->mp_payment_id)->toBe('999001')
        ->and($order->paid_at)->not->toBeNull()
        ->and($package->user_id)->toBe($client->id)
        ->and($package->company_id)->toBe($client->company_id)
        ->and($package->order_id)->toBe($order->id)
        ->and($package->status)->toBe(ClientPackageStatus::Active)
        ->and($package->stamps_total)->toBe(10)
        ->and($package->stamps_used)->toBe(0)
        ->and($package->start_date->toDateString())->toBe('2026-12-01')
        ->and($package->end_date->toDateString())->toBe('2027-11-30');

    Http::assertSent(fn ($request): bool => $request->method() === 'GET'
        && $request->url() === 'https://api.mercadopago.com/v1/payments/999001'
        && $request->hasHeader('Authorization', 'Bearer TEST-token'));
});

test('el mismo pago notificado dos veces crea un solo paquete', function () {
    $order = mpWebhookOrder(User::factory()->client()->create(), 'empresario', ['amount' => 180]);
    mpWebhookFakePayment(['external_reference' => "order:{$order->id}", 'transaction_amount' => 180]);

    mpWebhookSend('payment', '999001')->assertOk();
    mpWebhookSend('payment', '999001')->assertOk();

    expect(ClientPackage::query()->count())->toBe(1)
        ->and(ClientPackage::query()->sole()->stamps_total)->toBe(50)
        ->and(Order::query()->where('mp_payment_id', '999001')->count())->toBe(1);
});

test('un monto o moneda distintos no activan el paquete', function (array $payment) {
    $order = mpWebhookOrder(User::factory()->client()->create());
    mpWebhookFakePayment(['external_reference' => "order:{$order->id}", ...$payment]);

    mpWebhookSend('payment', '999001')->assertOk();

    expect($order->fresh()->status)->toBe(OrderStatus::Pending)
        ->and($order->fresh()->mp_payment_id)->toBeNull()
        ->and(ClientPackage::query()->count())->toBe(0);
})->with([
    'monto menor' => [['transaction_amount' => 49.99]],
    'monto mayor' => [['transaction_amount' => 500]],
    'otra moneda' => [['currency_id' => 'USD']],
    'sin monto' => [['transaction_amount' => null]],
]);

test('un pago rejected deja la orden en failed', function () {
    $order = mpWebhookOrder(User::factory()->client()->create());
    mpWebhookFakePayment(['external_reference' => "order:{$order->id}", 'status' => 'rejected']);

    mpWebhookSend('payment', '999001')->assertOk();

    expect($order->fresh()->status)->toBe(OrderStatus::Failed)
        ->and(ClientPackage::query()->count())->toBe(0);
});

test('un pago pending o in_process no cambia nada', function () {
    $order = mpWebhookOrder(User::factory()->client()->create());
    mpWebhookFakePayment(['external_reference' => "order:{$order->id}", 'status' => 'in_process']);

    mpWebhookSend('payment', '999001')->assertOk();

    expect($order->fresh()->status)->toBe(OrderStatus::Pending)
        ->and(ClientPackage::query()->count())->toBe(0);
});

test('un payment sin referencia de orden se ignora', function () {
    $order = mpWebhookOrder(User::factory()->client()->create());
    mpWebhookFakePayment(['external_reference' => 'sub:1']);

    mpWebhookSend('payment', '999001')->assertOk();

    expect($order->fresh()->status)->toBe(OrderStatus::Pending);
});

// --- suscripción (preapproval) --------------------------------------------

test('el primer authorized_payment activa Premium por un año', function () {
    $client = User::factory()->client()->create();
    $subscription = mpWebhookSubscription($client);
    mpWebhookFakeCharge('888001');

    mpWebhookSend('subscription_authorized_payment', '7001')->assertOk();

    $subscription->refresh();
    $order = Order::query()->sole();

    expect($subscription->hasStatus(SubscriptionStatusCode::Active))->toBeTrue()
        ->and($subscription->start_date->toDateString())->toBe('2026-12-01')
        ->and($subscription->end_date->toDateString())->toBe('2027-11-30')
        ->and($subscription->order_id)->toBe($order->id)
        ->and($order->kind)->toBe(OrderKind::Subscription)
        ->and($order->status)->toBe(OrderStatus::Paid)
        ->and($order->mp_payment_id)->toBe('888001');

    Http::assertSent(fn ($request): bool => $request->url() === 'https://api.mercadopago.com/authorized_payments/7001');
});

test('el segundo cobro renueva desde end_date + 1 y conserva el inicio', function () {
    test()->travelTo(CarbonImmutable::parse('2026-12-02 12:00:00', 'America/Mexico_City'));
    $client = User::factory()->client()->create();
    $subscription = mpWebhookSubscription($client, [
        'subscription_status_id' => SubscriptionStatus::idFor(SubscriptionStatusCode::Active),
        'start_date' => '2025-12-02',
        'end_date' => '2026-12-01',
    ], OrderStatus::Paid);
    $firstOrderId = $subscription->order_id;
    mpWebhookFakeCharge('888002');

    mpWebhookSend('subscription_authorized_payment', '7002')->assertOk();
    // Repetido: no renueva dos veces.
    mpWebhookSend('subscription_authorized_payment', '7002')->assertOk();

    $subscription->refresh();
    $renewal = Order::query()->where('kind', OrderKind::SubscriptionRenewal->value)->sole();

    expect($subscription->hasStatus(SubscriptionStatusCode::Active))->toBeTrue()
        ->and($subscription->start_date->toDateString())->toBe('2025-12-02')
        ->and($subscription->end_date->toDateString())->toBe('2027-12-01')
        ->and($subscription->order_id)->toBe($firstOrderId)
        ->and($renewal->status)->toBe(OrderStatus::Paid)
        ->and($renewal->mp_payment_id)->toBe('888002')
        ->and($renewal->mp_preapproval_id)->toBe('pre-1')
        ->and($renewal->amount)->toBe('1500.00')
        ->and($renewal->user_id)->toBe($client->id);
});

test('un cobro de renovación con monto distinto no renueva', function () {
    $subscription = mpWebhookSubscription(User::factory()->client()->create(), [
        'subscription_status_id' => SubscriptionStatus::idFor(SubscriptionStatusCode::Active),
        'start_date' => '2025-12-02',
        'end_date' => '2026-12-01',
    ], OrderStatus::Paid);
    mpWebhookFakeCharge('888003', ['transaction_amount' => 15]);

    mpWebhookSend('subscription_authorized_payment', '7003')->assertOk();

    expect($subscription->fresh()->end_date->toDateString())->toBe('2026-12-01')
        ->and(Order::query()->where('kind', OrderKind::SubscriptionRenewal->value)->count())->toBe(0);
});

test('un cobro no aprobado no activa la suscripción', function () {
    $subscription = mpWebhookSubscription(User::factory()->client()->create());
    mpWebhookFakeCharge('888004', ['payment' => ['id' => '888004', 'status' => 'rejected']]);

    mpWebhookSend('subscription_authorized_payment', '7004')->assertOk();

    expect($subscription->fresh()->hasStatus(SubscriptionStatusCode::Pending))->toBeTrue()
        ->and(Order::query()->sole()->status)->toBe(OrderStatus::Pending);
});

test('un preapproval paused desactiva la autorrenovación', function (string $status, bool $expected) {
    $subscription = mpWebhookSubscription(User::factory()->client()->create(), [
        'subscription_status_id' => SubscriptionStatus::idFor(SubscriptionStatusCode::Active),
        'start_date' => '2026-06-01',
        'end_date' => '2027-05-31',
    ], OrderStatus::Paid);
    Http::fake(['https://api.mercadopago.com/preapproval/*' => Http::response(['id' => 'pre-1', 'status' => $status])]);

    mpWebhookSend('subscription_preapproval', 'pre-1')->assertOk();

    expect($subscription->fresh()->auto_renew)->toBe($expected)
        // Pausar no vence ni cancela la suscripción: sigue hasta su fin.
        ->and($subscription->fresh()->hasStatus(SubscriptionStatusCode::Active))->toBeTrue();

    Http::assertSent(fn ($request): bool => $request->url() === 'https://api.mercadopago.com/preapproval/pre-1');
})->with([
    'paused' => ['paused', false],
    'cancelled' => ['cancelled', false],
    'authorized' => ['authorized', true],
]);

// --- cobro de una suscripción cancelada (checkout abandonado) -------------

function mpWebhookCancelled(User $user, string $preapprovalId): Subscription
{
    $subscription = mpWebhookSubscription($user, [
        'subscription_status_id' => SubscriptionStatus::idFor(SubscriptionStatusCode::Cancelled),
        'auto_renew' => false,
        'mp_preapproval_id' => $preapprovalId,
    ], OrderStatus::Cancelled);
    Order::query()->whereKey($subscription->order_id)->update(['mp_preapproval_id' => $preapprovalId]);

    return $subscription;
}

function mpWebhookActiveCount(User $user): int
{
    return Subscription::query()
        ->where('user_id', $user->id)
        ->where('subscription_status_id', SubscriptionStatus::idFor(SubscriptionStatusCode::Active))
        ->count();
}

test('el cobro de una suscripción cancelada la activa si no hay otra activa y cancela la pendiente', function () {
    Log::spy();
    $client = User::factory()->client()->create();
    $abandoned = mpWebhookCancelled($client, 'pre-a');
    $pending = mpWebhookSubscription($client, ['mp_preapproval_id' => 'pre-b']);
    mpWebhookFakeCharge('888010', ['preapproval_id' => 'pre-a']);
    Http::fake(['https://api.mercadopago.com/preapproval/*' => Http::response(['status' => 'cancelled'])]);

    mpWebhookSend('subscription_authorized_payment', '7010')->assertOk();

    $abandoned->refresh();
    $order = Order::query()->findOrFail($abandoned->order_id);

    expect($abandoned->hasStatus(SubscriptionStatusCode::Active))->toBeTrue()
        ->and($abandoned->start_date->toDateString())->toBe('2026-12-01')
        ->and($abandoned->end_date->toDateString())->toBe('2027-11-30')
        ->and($abandoned->auto_renew)->toBeTrue()
        ->and($order->kind)->toBe(OrderKind::Subscription)
        ->and($order->status)->toBe(OrderStatus::Paid)
        ->and($order->mp_payment_id)->toBe('888010')
        ->and($pending->fresh()->hasStatus(SubscriptionStatusCode::Cancelled))->toBeTrue()
        ->and(Order::query()->findOrFail($pending->order_id)->status)->toBe(OrderStatus::Cancelled)
        ->and(mpWebhookActiveCount($client))->toBe(1);

    Http::assertSent(fn ($request): bool => $request->method() === 'PUT'
        && $request->url() === 'https://api.mercadopago.com/preapproval/pre-b'
        && $request->data() === ['status' => 'cancelled']);
    Http::assertNotSent(fn ($request): bool => $request->url() === 'https://api.mercadopago.com/preapproval/pre-a');
    Log::shouldNotHaveReceived('warning');
});

test('el cobro de una suscripción cancelada con otra activa se registra pero no la activa', function () {
    Log::spy();
    $client = User::factory()->client()->create();
    $abandoned = mpWebhookCancelled($client, 'pre-a');
    $active = mpWebhookSubscription($client, [
        'subscription_status_id' => SubscriptionStatus::idFor(SubscriptionStatusCode::Active),
        'start_date' => '2026-11-15',
        'end_date' => '2027-11-14',
        'mp_preapproval_id' => 'pre-b',
    ], OrderStatus::Paid);
    mpWebhookFakeCharge('888011', ['preapproval_id' => 'pre-a']);
    Http::fake(['https://api.mercadopago.com/preapproval/*' => Http::response(['status' => 'cancelled'])]);

    mpWebhookSend('subscription_authorized_payment', '7011')->assertOk();
    // Repetido: no se registra otra orden ni se vuelve a pedir la cancelación.
    mpWebhookSend('subscription_authorized_payment', '7011')->assertOk();

    $order = Order::query()->findOrFail($abandoned->order_id);

    expect($abandoned->fresh()->hasStatus(SubscriptionStatusCode::Cancelled))->toBeTrue()
        ->and($abandoned->fresh()->start_date)->toBeNull()
        ->and($order->status)->toBe(OrderStatus::Paid)
        ->and($order->mp_payment_id)->toBe('888011')
        ->and(Order::query()->where('mp_payment_id', '888011')->count())->toBe(1)
        ->and($active->fresh()->hasStatus(SubscriptionStatusCode::Active))->toBeTrue()
        ->and($active->fresh()->end_date->toDateString())->toBe('2027-11-14')
        ->and(mpWebhookActiveCount($client))->toBe(1);

    $cancelRequests = Http::recorded(fn ($request): bool => $request->method() === 'PUT'
        && $request->url() === 'https://api.mercadopago.com/preapproval/pre-a'
        && $request->data() === ['status' => 'cancelled']);
    expect($cancelRequests)->toHaveCount(1);
    Http::assertNotSent(fn ($request): bool => $request->url() === 'https://api.mercadopago.com/preapproval/pre-b');

    Log::shouldHaveReceived('warning')->once()->with('billing.payment_on_duplicate_subscription', [
        'user_id' => $client->id,
        'company_id' => $client->company_id,
        'subscription_id' => $abandoned->id,
        'active_subscription_id' => $active->id,
        'order_id' => $order->id,
        'mp_payment_id' => '888011',
        'mp_preapproval_id' => 'pre-a',
        'previous_status' => 'cancelled',
    ]);
});

test('si falla la nueva cancelación en Mercado Pago el cobro igual queda registrado', function () {
    Log::spy();
    $client = User::factory()->client()->create();
    $abandoned = mpWebhookCancelled($client, 'pre-a');
    mpWebhookSubscription($client, [
        'subscription_status_id' => SubscriptionStatus::idFor(SubscriptionStatusCode::Active),
        'start_date' => '2026-11-15',
        'end_date' => '2027-11-14',
        'mp_preapproval_id' => 'pre-b',
    ], OrderStatus::Paid);
    mpWebhookFakeCharge('888012', ['preapproval_id' => 'pre-a']);
    Http::fake(['https://api.mercadopago.com/preapproval/*' => Http::response(['message' => 'error'], 500)]);

    mpWebhookSend('subscription_authorized_payment', '7012')->assertOk();

    expect(Order::query()->findOrFail($abandoned->order_id)->mp_payment_id)->toBe('888012')
        ->and(mpWebhookActiveCount($client))->toBe(1);
    Log::shouldHaveReceived('warning')->once()->with('billing.payment_on_duplicate_subscription', Mockery::on(
        fn (array $context): bool => $context['previous_status'] === 'cancelled',
    ));
});

test('pagar los dos checkouts nunca deja dos suscripciones activas', function () {
    Log::spy();
    $client = User::factory()->client()->create();
    // Abandonó el primero (pre-a) y abrió el segundo (pre-b), y pagó ambos.
    $first = mpWebhookCancelled($client, 'pre-a');
    $second = mpWebhookSubscription($client, ['mp_preapproval_id' => 'pre-b']);
    Http::fake([
        'https://api.mercadopago.com/authorized_payments/7020' => Http::response([
            'preapproval_id' => 'pre-a', 'transaction_amount' => 1500, 'currency_id' => 'MXN',
            'payment' => ['id' => '888020', 'status' => 'approved'],
        ]),
        'https://api.mercadopago.com/authorized_payments/7021' => Http::response([
            'preapproval_id' => 'pre-b', 'transaction_amount' => 1500, 'currency_id' => 'MXN',
            'payment' => ['id' => '888021', 'status' => 'approved'],
        ]),
        'https://api.mercadopago.com/preapproval/*' => Http::response(['status' => 'cancelled']),
    ]);
    mpWebhookFakeChargePayments();

    mpWebhookSend('subscription_authorized_payment', '7020')->assertOk();
    mpWebhookSend('subscription_authorized_payment', '7021')->assertOk();

    expect($first->fresh()->hasStatus(SubscriptionStatusCode::Active))->toBeTrue()
        ->and($second->fresh()->hasStatus(SubscriptionStatusCode::Cancelled))->toBeTrue()
        ->and(mpWebhookActiveCount($client))->toBe(1)
        ->and(Order::query()->whereIn('mp_payment_id', ['888020', '888021'])->where('status', OrderStatus::Paid->value)->count())->toBe(2);
    Log::shouldHaveReceived('warning')->once()->with('billing.payment_on_duplicate_subscription', Mockery::on(
        fn (array $context): bool => $context['previous_status'] === 'cancelled' && $context['subscription_id'] === $second->id,
    ));
});

// --- cobro tardío de una suscripción vencida ------------------------------

function mpWebhookExpired(User $user, string $preapprovalId): Subscription
{
    return mpWebhookSubscription($user, [
        'subscription_status_id' => SubscriptionStatus::idFor(SubscriptionStatusCode::Expired),
        'start_date' => '2025-11-21',
        'end_date' => '2026-11-20',
        'mp_preapproval_id' => $preapprovalId,
    ], OrderStatus::Paid);
}

test('el cobro tardío de una vencida con otra activa se registra pero no la reactiva', function () {
    Log::spy();
    $client = User::factory()->client()->create();
    $expired = mpWebhookExpired($client, 'pre-a');
    $active = mpWebhookSubscription($client, [
        'subscription_status_id' => SubscriptionStatus::idFor(SubscriptionStatusCode::Active),
        'start_date' => '2026-11-25',
        'end_date' => '2027-11-24',
        'mp_preapproval_id' => 'pre-b',
    ], OrderStatus::Paid);
    mpWebhookFakeCharge('888030', ['preapproval_id' => 'pre-a']);
    Http::fake(['https://api.mercadopago.com/preapproval/*' => Http::response(['status' => 'cancelled'])]);

    mpWebhookSend('subscription_authorized_payment', '7030')->assertOk();
    mpWebhookSend('subscription_authorized_payment', '7030')->assertOk();

    $order = Order::query()->where('mp_payment_id', '888030')->sole();

    expect($expired->fresh()->hasStatus(SubscriptionStatusCode::Expired))->toBeTrue()
        ->and($expired->fresh()->end_date->toDateString())->toBe('2026-11-20')
        ->and($active->fresh()->hasStatus(SubscriptionStatusCode::Active))->toBeTrue()
        ->and($active->fresh()->end_date->toDateString())->toBe('2027-11-24')
        ->and(mpWebhookActiveCount($client))->toBe(1)
        ->and($order->kind)->toBe(OrderKind::SubscriptionRenewal)
        ->and($order->status)->toBe(OrderStatus::Paid)
        ->and($order->user_id)->toBe($client->id);

    expect(Http::recorded(fn ($request): bool => $request->method() === 'PUT'
        && $request->url() === 'https://api.mercadopago.com/preapproval/pre-a'
        && $request->data() === ['status' => 'cancelled']))->toHaveCount(1);
    Http::assertNotSent(fn ($request): bool => $request->url() === 'https://api.mercadopago.com/preapproval/pre-b');

    Log::shouldHaveReceived('warning')->once()->with('billing.payment_on_duplicate_subscription', [
        'user_id' => $client->id,
        'company_id' => $client->company_id,
        'subscription_id' => $expired->id,
        'active_subscription_id' => $active->id,
        'order_id' => $order->id,
        'mp_payment_id' => '888030',
        'mp_preapproval_id' => 'pre-a',
        'previous_status' => 'expired',
    ]);
});

test('el cobro tardío de una vencida sin otra activa la reactiva desde hoy', function () {
    Log::spy();
    $client = User::factory()->client()->create();
    $expired = mpWebhookExpired($client, 'pre-a');
    mpWebhookFakeCharge('888031', ['preapproval_id' => 'pre-a']);
    Http::fake(['https://api.mercadopago.com/preapproval/*' => Http::response(['status' => 'cancelled'])]);

    mpWebhookSend('subscription_authorized_payment', '7031')->assertOk();

    $expired->refresh();

    expect($expired->hasStatus(SubscriptionStatusCode::Active))->toBeTrue()
        ->and($expired->start_date->toDateString())->toBe('2026-12-01')
        ->and($expired->end_date->toDateString())->toBe('2027-11-30')
        ->and(mpWebhookActiveCount($client))->toBe(1)
        ->and(Order::query()->where('mp_payment_id', '888031')->sole()->status)->toBe(OrderStatus::Paid);

    Http::assertNotSent(fn ($request): bool => $request->method() === 'PUT');
    Log::shouldNotHaveReceived('warning');
});

// --- cobro de una suscripción cuando ya hay otra activa -------------------

test('el primer cobro de una pendiente con otra activa la cancela y no la activa', function () {
    Log::spy();
    $client = User::factory()->client()->create();
    $active = mpWebhookSubscription($client, [
        'subscription_status_id' => SubscriptionStatus::idFor(SubscriptionStatusCode::Active),
        'start_date' => '2026-11-25',
        'end_date' => '2027-11-24',
        'mp_preapproval_id' => 'pre-a',
    ], OrderStatus::Paid);
    $pending = mpWebhookSubscription($client, ['mp_preapproval_id' => 'pre-b']);
    mpWebhookFakeCharge('888050', ['preapproval_id' => 'pre-b']);
    Http::fake(['https://api.mercadopago.com/preapproval/*' => Http::response(['status' => 'cancelled'])]);

    mpWebhookSend('subscription_authorized_payment', '7050')->assertOk();
    mpWebhookSend('subscription_authorized_payment', '7050')->assertOk();

    $order = Order::query()->findOrFail($pending->order_id);

    expect($pending->fresh()->hasStatus(SubscriptionStatusCode::Cancelled))->toBeTrue()
        ->and($pending->fresh()->start_date)->toBeNull()
        ->and($order->status)->toBe(OrderStatus::Paid)
        ->and($order->mp_payment_id)->toBe('888050')
        ->and($active->fresh()->end_date->toDateString())->toBe('2027-11-24')
        ->and(mpWebhookActiveCount($client))->toBe(1);

    // Una sola cancelación en Mercado Pago (cancelPending no avisa aparte).
    expect(Http::recorded(fn ($request): bool => $request->method() === 'PUT'
        && $request->url() === 'https://api.mercadopago.com/preapproval/pre-b'))->toHaveCount(1);
    Http::assertNotSent(fn ($request): bool => $request->url() === 'https://api.mercadopago.com/preapproval/pre-a');

    Log::shouldHaveReceived('warning')->once()->with('billing.payment_on_duplicate_subscription', [
        'user_id' => $client->id,
        'company_id' => $client->company_id,
        'subscription_id' => $pending->id,
        'active_subscription_id' => $active->id,
        'order_id' => $order->id,
        'mp_payment_id' => '888050',
        'mp_preapproval_id' => 'pre-b',
        'previous_status' => 'pending',
    ]);
});

test('el cobro de un Premium de otro client de la empresa con uno activo se registra, se cancela y no se activa', function () {
    Log::spy();
    $buyer = User::factory()->client()->create();
    $colleague = User::factory()->client()->create(['company_id' => $buyer->company_id]);
    $active = mpWebhookSubscription($buyer, [
        'subscription_status_id' => SubscriptionStatus::idFor(SubscriptionStatusCode::Active),
        'start_date' => '2026-11-25',
        'end_date' => '2027-11-24',
        'mp_preapproval_id' => 'pre-a',
    ], OrderStatus::Paid);
    $duplicate = mpWebhookSubscription($colleague, ['mp_preapproval_id' => 'pre-b']);
    mpWebhookFakeCharge('888060', ['preapproval_id' => 'pre-b']);
    Http::fake(['https://api.mercadopago.com/preapproval/*' => Http::response(['status' => 'cancelled'])]);

    mpWebhookSend('subscription_authorized_payment', '7060')->assertOk();
    mpWebhookSend('subscription_authorized_payment', '7060')->assertOk();

    $order = Order::query()->findOrFail($duplicate->order_id);

    expect($duplicate->fresh()->hasStatus(SubscriptionStatusCode::Cancelled))->toBeTrue()
        ->and($order->status)->toBe(OrderStatus::Paid)
        ->and($order->mp_payment_id)->toBe('888060')
        ->and($active->fresh()->hasStatus(SubscriptionStatusCode::Active))->toBeTrue()
        ->and(Subscription::query()->where('company_id', $buyer->company_id)
            ->where('subscription_status_id', SubscriptionStatus::idFor(SubscriptionStatusCode::Active))->count())->toBe(1);

    expect(Http::recorded(fn ($request): bool => $request->method() === 'PUT'
        && $request->url() === 'https://api.mercadopago.com/preapproval/pre-b'))->toHaveCount(1);

    Log::shouldHaveReceived('warning')->once()->with('billing.payment_on_duplicate_subscription', [
        'user_id' => $colleague->id,
        'company_id' => $buyer->company_id,
        'subscription_id' => $duplicate->id,
        'active_subscription_id' => $active->id,
        'order_id' => $order->id,
        'mp_payment_id' => '888060',
        'mp_preapproval_id' => 'pre-b',
        'previous_status' => 'pending',
    ]);
});

test('un Premium activo de otra empresa no impide activar el primer cobro', function () {
    mpWebhookSubscription(User::factory()->client()->create(), [
        'subscription_status_id' => SubscriptionStatus::idFor(SubscriptionStatusCode::Active),
        'start_date' => '2026-11-25',
        'end_date' => '2027-11-24',
        'mp_preapproval_id' => 'pre-ajena',
    ], OrderStatus::Paid);
    $pending = mpWebhookSubscription(User::factory()->client()->create());
    mpWebhookFakeCharge('888070');

    mpWebhookSend('subscription_authorized_payment', '7070')->assertOk();

    expect($pending->fresh()->hasStatus(SubscriptionStatusCode::Active))->toBeTrue();
});

test('vencida que cobra tarde y luego un checkout pendiente pagado: una sola activa', function () {
    Log::spy();
    $client = User::factory()->client()->create();
    $expired = mpWebhookExpired($client, 'pre-a');
    Http::fake([
        // 1. Al abrir el checkout nuevo, cancelar el preapproval vencido falla.
        'https://api.mercadopago.com/preapproval/*' => Http::response(['message' => 'internal_error'], 500),
        'https://api.mercadopago.com/preapproval' => Http::response(['id' => 'pre-b', 'init_point' => 'https://www.mercadopago.com.mx/subscriptions/checkout?preapproval_id=pre-b'], 201),
        'https://api.mercadopago.com/authorized_payments/7060' => Http::response([
            'preapproval_id' => 'pre-a', 'transaction_amount' => 1500, 'currency_id' => 'MXN',
            'payment' => ['id' => '888060', 'status' => 'approved'],
        ]),
        'https://api.mercadopago.com/authorized_payments/7061' => Http::response([
            'preapproval_id' => 'pre-b', 'transaction_amount' => 1500, 'currency_id' => 'MXN',
            'payment' => ['id' => '888061', 'status' => 'approved'],
        ]),
    ]);
    mpWebhookFakeChargePayments();

    actingAs($client, 'api')->postJson('/api/billing/checkout', ['package' => 'premium'])->assertCreated();
    $pending = Subscription::query()->where('mp_preapproval_id', 'pre-b')->sole();
    Log::shouldHaveReceived('warning', ['billing.mercadopago_cancel_expired_failed', Mockery::type('array')])->once();

    // 2. Llega el cobro tardío de la vencida: se reactiva (no hay otra activa).
    mpWebhookSend('subscription_authorized_payment', '7060')->assertOk();
    expect($expired->fresh()->hasStatus(SubscriptionStatusCode::Active))->toBeTrue();

    // 3. Luego se paga el checkout pendiente: ya hay otra activa.
    mpWebhookSend('subscription_authorized_payment', '7061')->assertOk();

    expect(mpWebhookActiveCount($client))->toBe(1)
        ->and($expired->fresh()->hasStatus(SubscriptionStatusCode::Active))->toBeTrue()
        ->and($expired->fresh()->end_date->toDateString())->toBe('2027-11-30')
        ->and($pending->fresh()->hasStatus(SubscriptionStatusCode::Cancelled))->toBeTrue()
        ->and(Order::query()->where('mp_payment_id', '888060')->sole()->status)->toBe(OrderStatus::Paid)
        ->and(Order::query()->where('mp_payment_id', '888061')->sole()->status)->toBe(OrderStatus::Paid);

    Log::shouldHaveReceived('warning', ['billing.payment_on_duplicate_subscription', Mockery::on(
        fn (array $context): bool => $context['subscription_id'] === $pending->id
            && $context['active_subscription_id'] === $expired->id
            && $context['mp_payment_id'] === '888061'
            && $context['previous_status'] === 'pending',
    )])->once();
});

// --- errores --------------------------------------------------------------

test('si la API de Mercado Pago falla responde 500 para que reintente', function (string $type, string $url) {
    $order = mpWebhookOrder(User::factory()->client()->create());
    Http::fake([$url => Http::response(['message' => 'internal_error'], 500)]);

    mpWebhookSend($type, '999001')->assertStatus(500)->assertExactJson(['message' => 'Error al procesar la notificación.']);

    expect($order->fresh()->status)->toBe(OrderStatus::Pending)
        ->and(ClientPackage::query()->count())->toBe(0);
})->with([
    'payment' => ['payment', 'https://api.mercadopago.com/v1/payments/*'],
    'authorized_payment' => ['subscription_authorized_payment', 'https://api.mercadopago.com/authorized_payments/*'],
    'preapproval' => ['subscription_preapproval', 'https://api.mercadopago.com/preapproval/*'],
]);

// --- registro del pago (tabla payment, PaymentService) ---------------------

test('un payment approved queda registrado en payment y ligado a la orden', function () {
    $order = mpWebhookOrder(User::factory()->client()->create());
    mpWebhookFakePayment([
        'external_reference' => "order:{$order->id}",
        'authorization_code' => 'AUTH01',
        'card' => ['first_six_digits' => '450995', 'last_four_digits' => '3704', 'cardholder' => ['name' => 'APRO']],
        'payer' => ['email' => 'cliente@example.com'],
    ]);

    mpWebhookSend('payment', '999001')->assertOk();

    $payment = OrderPayment::query()->sole();
    $order->refresh();

    expect($order->status)->toBe(OrderStatus::Paid)
        ->and($order->payment_id)->toBe($payment->id)
        ->and($order->orderStatus->name)->toBe('paid')
        ->and($payment->mp_payment_id)->toBe('999001')
        ->and($payment->type->key())->toBe(PaymentTypeKey::CreditCard)
        ->and($payment->statusKey())->toBe(PaymentStatusKey::Approved)
        ->and($payment->card_numbers)->toBe('**** 3704')
        ->and($payment->card_name)->toBe('APRO')
        ->and($payment->authorization_code)->toBe('AUTH01')
        ->and($payment->total)->toBe('50.0000')
        ->and($payment->getRawOriginal('response'))->not->toContain('450995')
        ->and($payment->getRawOriginal('response'))->not->toContain('cliente@example.com');
});

test('un pago OXXO pendiente se registra con referencia y vencimiento sin activar el paquete', function () {
    $order = mpWebhookOrder(User::factory()->client()->create());
    mpWebhookFakePayment([
        'external_reference' => "order:{$order->id}",
        'status' => 'pending',
        'payment_type_id' => 'ticket',
        'payment_method_id' => 'oxxo',
        'date_of_expiration' => '2026-12-04T23:59:59.000-06:00',
        'transaction_details' => ['payment_method_reference_id' => '98765432'],
    ]);

    mpWebhookSend('payment', '999001')->assertOk();

    $payment = OrderPayment::query()->sole();

    expect($order->fresh()->status)->toBe(OrderStatus::Pending)
        ->and($order->fresh()->payment_id)->toBe($payment->id)
        ->and(ClientPackage::query()->count())->toBe(0)
        ->and($payment->type->key())->toBe(PaymentTypeKey::Cash)
        ->and($payment->statusKey())->toBe(PaymentStatusKey::Pending)
        ->and($payment->authorization_code)->toBe('98765432')
        ->and($payment->expire_date)->not->toBeNull()
        ->and($payment->card_numbers)->toBeNull();
});

test('un pago rejected se registra y la orden queda failed', function () {
    $order = mpWebhookOrder(User::factory()->client()->create());
    mpWebhookFakePayment(['external_reference' => "order:{$order->id}", 'status' => 'rejected']);

    mpWebhookSend('payment', '999001')->assertOk();

    expect($order->fresh()->status)->toBe(OrderStatus::Failed)
        ->and(OrderPayment::query()->sole()->statusKey())->toBe(PaymentStatusKey::Rejected)
        ->and($order->fresh()->payment_id)->toBe(OrderPayment::query()->sole()->id);
});

test('un pago que no se puede registrar no activa el paquete, avisa y responde 200', function (array $payment, string $exception) {
    Log::spy();
    $order = mpWebhookOrder(User::factory()->client()->create());
    mpWebhookFakePayment(['external_reference' => "order:{$order->id}", ...$payment]);

    mpWebhookSend('payment', '999001')->assertOk()->assertExactJson(['received' => true]);

    expect($order->fresh()->status)->toBe(OrderStatus::Pending)
        ->and($order->fresh()->payment_id)->toBeNull()
        ->and(ClientPackage::query()->count())->toBe(0)
        ->and(OrderPayment::query()->count())->toBe(0);

    Log::shouldHaveReceived('warning', ['billing.mercadopago_payment_not_recorded', Mockery::on(
        fn (array $context): bool => $context['order_id'] === $order->id
            && $context['mp_payment_id'] === 999001
            && $context['exception'] === $exception,
    )])->once();
})->with([
    'método no soportado' => [['payment_type_id' => 'digital_currency'], 'App\Services\Payments\Exceptions\UnsupportedPaymentMethod'],
    'sin payment_type_id' => [['payment_type_id' => null], 'App\Services\Payments\Exceptions\InvalidMercadoPagoPayment'],
]);

test('el cobro de Premium consulta /v1/payments y queda registrado antes de activar', function () {
    $subscription = mpWebhookSubscription(User::factory()->client()->create());
    mpWebhookFakeCharge('888001');

    mpWebhookSend('subscription_authorized_payment', '7001')->assertOk();

    $payment = OrderPayment::query()->sole();
    $order = Order::query()->sole();

    expect($subscription->fresh()->hasStatus(SubscriptionStatusCode::Active))->toBeTrue()
        ->and($order->status)->toBe(OrderStatus::Paid)
        ->and($order->payment_id)->toBe($payment->id)
        ->and($payment->mp_payment_id)->toBe('888001')
        ->and($payment->type->key())->toBe(PaymentTypeKey::CreditCard)
        ->and($payment->card_numbers)->toBe('**** 3704')
        ->and($payment->total)->toBe('1500.0000');

    Http::assertSent(fn ($request): bool => $request->method() === 'GET'
        && $request->url() === 'https://api.mercadopago.com/v1/payments/888001');
});

test('la renovación de Premium crea su orden ligada a su propio pago', function () {
    test()->travelTo(CarbonImmutable::parse('2026-12-02 12:00:00', 'America/Mexico_City'));
    $subscription = mpWebhookSubscription(User::factory()->client()->create(), [
        'subscription_status_id' => SubscriptionStatus::idFor(SubscriptionStatusCode::Active),
        'start_date' => '2025-12-02',
        'end_date' => '2026-12-01',
    ], OrderStatus::Paid);
    mpWebhookFakeCharge('888002');

    mpWebhookSend('subscription_authorized_payment', '7002')->assertOk();
    mpWebhookSend('subscription_authorized_payment', '7002')->assertOk();

    $renewal = Order::query()->where('kind', OrderKind::SubscriptionRenewal->value)->sole();

    expect(OrderPayment::query()->sole()->mp_payment_id)->toBe('888002')
        ->and($renewal->payment_id)->toBe(OrderPayment::query()->sole()->id)
        ->and($renewal->status)->toBe(OrderStatus::Paid)
        ->and($renewal->orderStatus->name)->toBe('paid')
        ->and($renewal->packages->pluck('id')->all())->toBe([$subscription->package_id])
        ->and(Order::query()->find($subscription->order_id)->payment_id)->toBeNull();
});

test('un cobro de Premium con un método no soportado no activa la suscripción', function () {
    Log::spy();
    $subscription = mpWebhookSubscription(User::factory()->client()->create());
    Http::fake(['https://api.mercadopago.com/authorized_payments/*' => Http::response([
        'id' => 7001, 'preapproval_id' => 'pre-1', 'transaction_amount' => 1500, 'currency_id' => 'MXN',
        'payment' => ['id' => '888001', 'status' => 'approved'],
    ])]);
    mpWebhookFakeChargePayments(['payment_type_id' => 'digital_currency']);

    mpWebhookSend('subscription_authorized_payment', '7001')->assertOk();

    expect($subscription->fresh()->hasStatus(SubscriptionStatusCode::Pending))->toBeTrue()
        ->and(Order::query()->sole()->status)->toBe(OrderStatus::Pending)
        ->and(Order::query()->sole()->mp_payment_id)->toBeNull()
        ->and(OrderPayment::query()->count())->toBe(0);

    Log::shouldHaveReceived('warning', ['billing.mercadopago_payment_not_recorded', Mockery::on(
        fn (array $context): bool => $context['mp_payment_id'] === 888001
            && $context['payment_type_id'] === 'digital_currency',
    )])->once();
});

test('si falla GET /v1/payments en un cobro de Premium responde 500 y no activa', function () {
    $subscription = mpWebhookSubscription(User::factory()->client()->create());
    Http::fake([
        'https://api.mercadopago.com/authorized_payments/*' => Http::response([
            'id' => 7001, 'preapproval_id' => 'pre-1', 'transaction_amount' => 1500, 'currency_id' => 'MXN',
            'payment' => ['id' => '888001', 'status' => 'approved'],
        ]),
        'https://api.mercadopago.com/v1/payments/*' => Http::response(['message' => 'internal_error'], 500),
    ]);

    mpWebhookSend('subscription_authorized_payment', '7001')->assertStatus(500);

    expect($subscription->fresh()->hasStatus(SubscriptionStatusCode::Pending))->toBeTrue()
        ->and(Order::query()->sole()->status)->toBe(OrderStatus::Pending)
        ->and(OrderPayment::query()->count())->toBe(0);
});
