<?php

use App\Enums\ClientPackageStatus;
use App\Enums\OrderKind;
use App\Enums\OrderStatus;
use App\Enums\SubscriptionStatusCode;
use App\Enums\UserRole;
use App\Models\ClientPackage;
use App\Models\Order;
use App\Models\Package;
use App\Models\Subscription;
use App\Models\SubscriptionStatus;
use App\Models\User;
use App\Services\Payments\Factories\CreditCardPaymentFactory;
use App\Services\Payments\PaymentService;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;

/*
 * Contratación por la API. Mercado Pago está simulado con Http::fake;
 * Pest.php ya prohíbe peticiones reales.
 */
beforeEach(function () {
    test()->travelTo(CarbonImmutable::parse('2026-12-01 12:00:00', 'America/Mexico_City'));
    config([
        'services.mercadopago.access_token' => 'TEST-token',
        'services.mercadopago.base_url' => 'https://api.mercadopago.com',
        'services.mercadopago.notification_url' => 'https://api.facturapro.test/api/webhooks/mercadopago',
        'services.mercadopago.back_url' => 'https://app.facturapro.test/billing',
        'services.mercadopago.sandbox' => true,
    ]);
});

function billingHttpFakeMercadoPago(): void
{
    Http::fake([
        'https://api.mercadopago.com/checkout/preferences' => Http::response([
            'id' => 'pref-1',
            'init_point' => 'https://www.mercadopago.com.mx/checkout/v1/redirect?pref_id=pref-1',
            'sandbox_init_point' => 'https://sandbox.mercadopago.com.mx/checkout/v1/redirect?pref_id=pref-1',
        ], 201),
        'https://api.mercadopago.com/preapproval' => Http::sequence()
            ->push(['id' => 'pre-1', 'init_point' => 'https://www.mercadopago.com.mx/subscriptions/checkout?preapproval_id=pre-1'], 201)
            ->push(['id' => 'pre-2', 'init_point' => 'https://www.mercadopago.com.mx/subscriptions/checkout?preapproval_id=pre-2'], 201),
        'https://api.mercadopago.com/preapproval/*' => Http::response(['status' => 'cancelled']),
    ]);
}

function billingHttpActivePremium(User $user): Subscription
{
    return Subscription::create([
        'user_id' => $user->id,
        'company_id' => $user->company_id,
        'package_id' => Package::query()->where('code', 'premium')->value('id'),
        'subscription_status_id' => SubscriptionStatus::idFor(SubscriptionStatusCode::Active),
        'start_date' => '2026-06-01',
        'end_date' => '2027-05-31',
        'auto_renew' => true,
        'mp_preapproval_id' => 'pre-activa',
    ]);
}

test('el catálogo trae los 3 paquetes', function () {
    $client = User::factory()->client()->create();

    $packages = actingAs($client, 'api')->getJson('/api/billing/packages')->assertOk()->json('data');

    expect($packages)->toBe([
        [
            'code' => 'basico', 'name' => 'Básico', 'type' => 'package', 'stamps' => 10, 'unlimited' => false,
            'price' => '50.00', 'currency' => 'MXN', 'plan' => 'paquete', 'validity_months' => 12, 'auto_renew' => false,
        ],
        [
            'code' => 'empresario', 'name' => 'Empresario', 'type' => 'package', 'stamps' => 50, 'unlimited' => false,
            'price' => '180.00', 'currency' => 'MXN', 'plan' => 'paquete', 'validity_months' => 12, 'auto_renew' => false,
        ],
        [
            'code' => 'premium', 'name' => 'Premium', 'type' => 'subscription', 'stamps' => null, 'unlimited' => true,
            'price' => '1500.00', 'currency' => 'MXN', 'plan' => 'anual', 'validity_months' => 12, 'auto_renew' => true,
        ],
    ]);
});

test('las rutas de billing piden autenticación', function () {
    getJson('/api/billing/packages')->assertUnauthorized();
    postJson('/api/billing/checkout', ['package' => 'basico'])->assertUnauthorized();
});

test('solo un Client puede hacer checkout', function (UserRole $role) {
    billingHttpFakeMercadoPago();
    $user = User::factory()->create(['role' => $role]);

    actingAs($user, 'api')->postJson('/api/billing/checkout', ['package' => 'basico'])
        ->assertForbidden()
        ->assertExactJson([
            'message' => 'Solo las cuentas de cliente pueden contratar paquetes y suscripciones.',
            'code' => 'ROLE_NOT_ALLOWED',
        ]);

    expect(Order::query()->count())->toBe(0);
    Http::assertNothingSent();
})->with([
    'Admin' => [UserRole::Admin],
    'Accountant' => [UserRole::Accountant],
    'Sales' => [UserRole::Sales],
    'Employee' => [UserRole::Employee],
]);

test('un paquete inexistente no pasa la validación', function () {
    actingAs(User::factory()->client()->create(), 'api')
        ->postJson('/api/billing/checkout', ['package' => 'oro'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['package']);
});

test('sin access token el checkout responde 503 sin crear órdenes', function () {
    config(['services.mercadopago.access_token' => null]);

    actingAs(User::factory()->client()->create(), 'api')
        ->postJson('/api/billing/checkout', ['package' => 'basico'])
        ->assertStatus(503)
        ->assertJsonPath('code', 'PAYMENT_PROVIDER_UNAVAILABLE');

    expect(Order::query()->count())->toBe(0);
});

test('checkout de Básico crea una orden pendiente y devuelve la URL de Checkout Pro', function () {
    billingHttpFakeMercadoPago();
    $client = User::factory()->client()->create(['email' => 'cliente@example.com']);

    $response = actingAs($client, 'api')->postJson('/api/billing/checkout', ['package' => 'basico'])->assertCreated();
    $order = Order::query()->sole();

    expect($response->json())->toBe([
        'order_id' => $order->id,
        'checkout_url' => 'https://sandbox.mercadopago.com.mx/checkout/v1/redirect?pref_id=pref-1',
    ])
        ->and($order->user_id)->toBe($client->id)
        ->and($order->company_id)->toBe($client->company_id)
        ->and($order->kind)->toBe(OrderKind::Package)
        ->and($order->status)->toBe(OrderStatus::Pending)
        ->and($order->amount)->toBe('50.00')
        ->and($order->mp_preference_id)->toBe('pref-1')
        ->and($order->mp_payment_id)->toBeNull()
        ->and(Subscription::query()->count())->toBe(0);

    Http::assertSent(function (HttpRequest $request) use ($order): bool {
        return $request->method() === 'POST'
            && $request->url() === 'https://api.mercadopago.com/checkout/preferences'
            && $request->hasHeader('Authorization', 'Bearer TEST-token')
            && $request->hasHeader('X-Idempotency-Key', "order-{$order->id}")
            && $request['external_reference'] === "order:{$order->id}"
            && $request['items'][0]['unit_price'] === 50.0
            && $request['items'][0]['currency_id'] === 'MXN'
            && $request['payer']['email'] === 'cliente@example.com'
            && $request['notification_url'] === 'https://api.facturapro.test/api/webhooks/mercadopago';
    });
});

test('fuera de sandbox se usa el init_point de producción', function () {
    billingHttpFakeMercadoPago();
    config(['services.mercadopago.sandbox' => false]);

    actingAs(User::factory()->client()->create(), 'api')
        ->postJson('/api/billing/checkout', ['package' => 'empresario'])
        ->assertCreated()
        ->assertJsonPath('checkout_url', 'https://www.mercadopago.com.mx/checkout/v1/redirect?pref_id=pref-1');
});

test('checkout de Premium crea una suscripción pendiente y un preapproval anual', function () {
    billingHttpFakeMercadoPago();
    $client = User::factory()->client()->create(['email' => 'cliente@example.com']);

    $response = actingAs($client, 'api')->postJson('/api/billing/checkout', ['package' => 'premium'])->assertCreated();
    $subscription = Subscription::query()->sole();
    $order = Order::query()->sole();

    expect($response->json('checkout_url'))->toBe('https://www.mercadopago.com.mx/subscriptions/checkout?preapproval_id=pre-1')
        ->and($response->json('order_id'))->toBe($order->id)
        ->and($subscription->hasStatus(SubscriptionStatusCode::Pending))->toBeTrue()
        ->and($subscription->auto_renew)->toBeTrue()
        ->and($subscription->mp_preapproval_id)->toBe('pre-1')
        ->and($subscription->order_id)->toBe($order->id)
        ->and($subscription->start_date)->toBeNull()
        ->and($order->kind)->toBe(OrderKind::Subscription)
        ->and($order->status)->toBe(OrderStatus::Pending)
        ->and($order->amount)->toBe('1500.00')
        ->and($order->mp_preapproval_id)->toBe('pre-1');

    Http::assertSent(fn (HttpRequest $request): bool => $request->method() === 'POST'
        && $request->url() === 'https://api.mercadopago.com/preapproval'
        && $request->hasHeader('X-Idempotency-Key', "subscription-{$subscription->id}")
        && $request['external_reference'] === "sub:{$subscription->id}"
        && $request['payer_email'] === 'cliente@example.com'
        && $request['auto_recurring'] === ['frequency' => 12, 'frequency_type' => 'months', 'transaction_amount' => 1500.0, 'currency_id' => 'MXN']);
});

test('un segundo Premium con uno activo responde 409', function () {
    billingHttpFakeMercadoPago();
    $client = User::factory()->client()->create();
    billingHttpActivePremium($client);

    actingAs($client, 'api')->postJson('/api/billing/checkout', ['package' => 'premium'])
        ->assertStatus(409)
        ->assertExactJson(['message' => 'Tu empresa ya tiene una suscripción anual activa.', 'code' => 'SUBSCRIPTION_EXISTS']);

    expect(Subscription::query()->count())->toBe(1)
        ->and(Order::query()->count())->toBe(0);
    Http::assertNothingSent();
});

test('con Premium activo todavía se puede comprar un paquete', function () {
    billingHttpFakeMercadoPago();
    $client = User::factory()->client()->create();
    billingHttpActivePremium($client);

    actingAs($client, 'api')->postJson('/api/billing/checkout', ['package' => 'basico'])->assertCreated();
});

test('un checkout de Premium abandonado se reemplaza por el nuevo', function () {
    billingHttpFakeMercadoPago();
    $client = User::factory()->client()->create();

    actingAs($client, 'api')->postJson('/api/billing/checkout', ['package' => 'premium'])->assertCreated();
    $abandoned = Subscription::query()->sole();
    $abandonedOrder = Order::query()->sole();

    actingAs($client, 'api')->postJson('/api/billing/checkout', ['package' => 'premium'])->assertCreated();
    $current = Subscription::query()->latest('id')->first();

    expect(Subscription::query()->count())->toBe(2)
        ->and($abandoned->fresh()->hasStatus(SubscriptionStatusCode::Cancelled))->toBeTrue()
        ->and($abandoned->fresh()->auto_renew)->toBeFalse()
        ->and($abandonedOrder->fresh()->status)->toBe(OrderStatus::Cancelled)
        ->and($current->hasStatus(SubscriptionStatusCode::Pending))->toBeTrue()
        ->and($current->mp_preapproval_id)->toBe('pre-2');

    // El preapproval abandonado se cancela en Mercado Pago.
    Http::assertSent(fn (HttpRequest $request): bool => $request->method() === 'PUT'
        && $request->url() === 'https://api.mercadopago.com/preapproval/pre-1'
        && $request->data() === ['status' => 'cancelled']);
});

test('si Mercado Pago está caído el checkout de un paquete responde 503 y la orden queda failed', function () {
    Http::fake(['https://api.mercadopago.com/*' => Http::response(['message' => 'internal_error'], 500)]);
    $client = User::factory()->client()->create();

    actingAs($client, 'api')->postJson('/api/billing/checkout', ['package' => 'basico'])
        ->assertStatus(503)
        ->assertExactJson(['message' => 'No se pudo comunicar con Mercado Pago. Inténtalo de nuevo.', 'code' => 'PAYMENT_PROVIDER_ERROR']);

    expect(Order::query()->sole()->status)->toBe(OrderStatus::Failed);
});

test('si Mercado Pago está caído el checkout de Premium cancela la suscripción y la orden queda failed', function () {
    // Primero falla; el siguiente intento ya responde.
    Http::fake(['https://api.mercadopago.com/preapproval' => Http::sequence()
        ->push(['message' => 'internal_error'], 500)
        ->push(['id' => 'pre-2', 'init_point' => 'https://www.mercadopago.com.mx/subscriptions/checkout?preapproval_id=pre-2'], 201),
    ]);
    $client = User::factory()->client()->create();

    actingAs($client, 'api')->postJson('/api/billing/checkout', ['package' => 'premium'])
        ->assertStatus(503)
        ->assertJsonPath('code', 'PAYMENT_PROVIDER_ERROR');

    expect(Order::query()->sole()->status)->toBe(OrderStatus::Failed)
        ->and(Subscription::query()->sole()->hasStatus(SubscriptionStatusCode::Cancelled))->toBeTrue();

    // Con la anterior cancelada, otro intento sí puede crear una nueva.
    actingAs($client, 'api')->postJson('/api/billing/checkout', ['package' => 'premium'])->assertCreated();
    expect(Subscription::query()->latest('id')->first()->mp_preapproval_id)->toBe('pre-2');
});

function billingHttpExpiredPremium(User $user, ?string $preapprovalId): Subscription
{
    return Subscription::create([
        'user_id' => $user->id,
        'company_id' => $user->company_id,
        'package_id' => Package::query()->where('code', 'premium')->value('id'),
        'subscription_status_id' => SubscriptionStatus::idFor(SubscriptionStatusCode::Expired),
        'start_date' => '2025-11-01',
        'end_date' => '2026-10-31',
        'auto_renew' => true,
        'mp_preapproval_id' => $preapprovalId,
    ]);
}

test('un checkout nuevo de Premium cancela los preapproval de sus suscripciones vencidas', function () {
    billingHttpFakeMercadoPago();
    $client = User::factory()->client()->create();
    billingHttpExpiredPremium($client, 'pre-vieja-1');
    billingHttpExpiredPremium($client, 'pre-vieja-2');
    billingHttpExpiredPremium($client, null);
    // De otro usuario: no se toca.
    billingHttpExpiredPremium(User::factory()->client()->create(), 'pre-ajena');

    actingAs($client, 'api')->postJson('/api/billing/checkout', ['package' => 'premium'])->assertCreated();

    $cancelled = Http::recorded(fn (HttpRequest $request): bool => $request->method() === 'PUT')
        ->map(fn (array $pair): array => [$pair[0]->url(), $pair[0]->data()])
        ->values()
        ->all();

    expect($cancelled)->toBe([
        ['https://api.mercadopago.com/preapproval/pre-vieja-1', ['status' => 'cancelled']],
        ['https://api.mercadopago.com/preapproval/pre-vieja-2', ['status' => 'cancelled']],
    ])
        ->and(Subscription::query()->latest('id')->first()->hasStatus(SubscriptionStatusCode::Pending))->toBeTrue();
});

test('si Mercado Pago falla al cancelar un preapproval vencido el checkout continúa', function () {
    Log::spy();
    Http::fake([
        'https://api.mercadopago.com/preapproval/*' => Http::response(['message' => 'internal_error'], 500),
        'https://api.mercadopago.com/preapproval' => Http::response(['id' => 'pre-nueva', 'init_point' => 'https://www.mercadopago.com.mx/subscriptions/checkout?preapproval_id=pre-nueva'], 201),
    ]);
    $client = User::factory()->client()->create();
    $expired = billingHttpExpiredPremium($client, 'pre-vieja');

    actingAs($client, 'api')->postJson('/api/billing/checkout', ['package' => 'premium'])
        ->assertCreated()
        ->assertJsonPath('checkout_url', 'https://www.mercadopago.com.mx/subscriptions/checkout?preapproval_id=pre-nueva');

    expect(Subscription::query()->latest('id')->first()->mp_preapproval_id)->toBe('pre-nueva')
        ->and($expired->fresh()->hasStatus(SubscriptionStatusCode::Expired))->toBeTrue();

    Log::shouldHaveReceived('warning')->once()->with('billing.mercadopago_cancel_expired_failed', Mockery::on(
        fn (array $context): bool => $context['subscription_id'] === $expired->id && $context['mp_preapproval_id'] === 'pre-vieja',
    ));
});

test('un checkout de paquete no toca los preapproval vencidos', function () {
    billingHttpFakeMercadoPago();
    $client = User::factory()->client()->create();
    billingHttpExpiredPremium($client, 'pre-vieja');

    actingAs($client, 'api')->postJson('/api/billing/checkout', ['package' => 'basico'])->assertCreated();

    Http::assertNotSent(fn (HttpRequest $request): bool => $request->method() === 'PUT');
});

test('GET /api/billing/me devuelve saldo, suscripción y órdenes del usuario', function () {
    billingHttpFakeMercadoPago();
    $client = User::factory()->client()->create();
    billingHttpActivePremium($client);
    actingAs($client, 'api')->postJson('/api/billing/checkout', ['package' => 'basico'])->assertCreated();

    $me = actingAs($client, 'api')->getJson('/api/billing/me')->assertOk();

    expect($me->json('balance.unlimited'))->toBeTrue()
        ->and($me->json('subscription'))->toBe([
            'id' => Subscription::query()->sole()->id,
            'package' => 'Premium',
            'status' => 'active',
            'start_date' => '2026-06-01',
            'end_date' => '2027-05-31',
            'auto_renew' => true,
            'auto_renew_can_be_disabled_until' => '2027-05-24',
        ])
        ->and($me->json('orders'))->toHaveCount(1)
        ->and($me->json('orders.0.status'))->toBe('pending');

    // Otro Client no ve nada de este.
    actingAs(User::factory()->client()->create(), 'api')->getJson('/api/billing/me')
        ->assertOk()
        ->assertJsonPath('subscription', null)
        ->assertJsonPath('orders', [])
        ->assertJsonPath('balance.available', 0);
});

test('PATCH auto-renew pausa el preapproval y aplica el límite de 7 días', function () {
    Http::fake(['https://api.mercadopago.com/preapproval/*' => Http::response(['status' => 'paused'])]);
    $client = User::factory()->client()->create();
    $subscription = billingHttpActivePremium($client);

    actingAs($client, 'api')->patchJson('/api/billing/subscription/auto-renew', ['enabled' => false])
        ->assertOk()
        ->assertJsonPath('subscription.auto_renew', false);

    $subscription->refresh()->forceFill(['end_date' => '2026-12-07', 'auto_renew' => true])->save();

    actingAs($client, 'api')->patchJson('/api/billing/subscription/auto-renew', ['enabled' => false])
        ->assertUnprocessable()
        ->assertJsonPath('code', 'AUTO_RENEW_DEADLINE_PASSED');

    actingAs(User::factory()->client()->create(), 'api')->patchJson('/api/billing/subscription/auto-renew', ['enabled' => false])
        ->assertNotFound()
        ->assertJsonPath('code', 'SUBSCRIPTION_NOT_FOUND');
});

// --- método de pago en Checkout Pro (PaymentService::configureCheckout) ----

test('sin payment_method la preferencia excluye solo los tipos sin fábrica registrada', function () {
    billingHttpFakeMercadoPago();

    actingAs(User::factory()->client()->create(), 'api')
        ->postJson('/api/billing/checkout', ['package' => 'basico'])->assertCreated();

    Http::assertSent(function (HttpRequest $request): bool {
        if ($request->url() !== 'https://api.mercadopago.com/checkout/preferences') {
            return false;
        }
        $excluded = array_column($request['payment_methods']['excluded_payment_types'] ?? [], 'id');

        return ! in_array('credit_card', $excluded, true)
            && ! in_array('ticket', $excluded, true)
            && ! in_array('bank_transfer', $excluded, true)
            && in_array('digital_currency', $excluded, true)
            && ! isset($request['date_of_expiration']);
    });
});

test('con payment_method la preferencia ofrece solo ese método', function () {
    billingHttpFakeMercadoPago();

    actingAs(User::factory()->client()->create(), 'api')
        ->postJson('/api/billing/checkout', ['package' => 'basico', 'payment_method' => 'ticket'])->assertCreated();

    Http::assertSent(function (HttpRequest $request): bool {
        if ($request->url() !== 'https://api.mercadopago.com/checkout/preferences') {
            return false;
        }
        $excluded = array_column($request['payment_methods']['excluded_payment_types'], 'id');

        return ! in_array('ticket', $excluded, true)
            && in_array('credit_card', $excluded, true)
            && in_array('account_money', $excluded, true)
            // OXXO: vigencia de 72 h desde 2026-12-01 12:00 (hora de México).
            && str_starts_with((string) $request['date_of_expiration'], '2026-12-04T')
            && $request['external_reference'] !== null;
    });
});

test('un payment_method inválido o no registrado no pasa la validación', function (string $method) {
    Http::fake();
    config(['payments.methods' => [CreditCardPaymentFactory::class]]);
    app()->forgetInstance(PaymentService::class);

    actingAs(User::factory()->client()->create(), 'api')
        ->postJson('/api/billing/checkout', ['package' => 'basico', 'payment_method' => $method])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('payment_method');

    expect(Order::query()->count())->toBe(0);
    Http::assertNothingSent();
})->with([
    'no existe' => ['bitcoin'],
    'no registrado' => ['ticket'],
    'alias, no es un tipo propio' => ['prepaid_card'],
]);

test('Premium no admite payment_method', function () {
    Http::fake();

    actingAs(User::factory()->client()->create(), 'api')
        ->postJson('/api/billing/checkout', ['package' => 'premium', 'payment_method' => 'credit_card'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('payment_method');

    expect(Subscription::query()->count())->toBe(0)
        ->and(Order::query()->count())->toBe(0);
    Http::assertNothingSent();
});

// --- planes por empresa: los ve todo el equipo y hay a lo más un Premium ----

/** Otro usuario de la misma empresa que $user. */
function billingHttpColleague(User $user, UserRole $role = UserRole::Client): User
{
    return User::factory()->create(['role' => $role, 'company_id' => $user->company_id]);
}

/** Paquete vigente comprado (y pagado) por $user. */
function billingHttpPaidPackage(User $user, string $code = 'empresario'): ClientPackage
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
        'status' => ClientPackageStatus::Active,
        'stamps_total' => (int) $package->stamps,
        'start_date' => '2026-11-01',
        'end_date' => '2027-10-31',
    ]);
}

test('el segundo client de la empresa ve el plan que compró el primero', function () {
    $buyer = User::factory()->client()->create();
    $subscription = billingHttpActivePremium($buyer);
    $package = billingHttpPaidPackage($buyer);
    $colleague = billingHttpColleague($buyer);

    $me = actingAs($colleague, 'api')->getJson('/api/billing/me')->assertOk();

    expect($me->json('subscription.id'))->toBe($subscription->id)
        ->and($me->json('subscription.package'))->toBe('Premium')
        ->and($me->json('subscription.status'))->toBe('active')
        ->and($me->json('balance.unlimited'))->toBeTrue()
        ->and($me->json('balance.packages'))->toHaveCount(1)
        ->and($me->json('balance.packages.0.id'))->toBe($package->id)
        // Las órdenes siguen siendo las de cada usuario.
        ->and($me->json('orders'))->toBe([]);
});

test('cualquier rol de la empresa ve el plan actual', function (UserRole $role) {
    $buyer = User::factory()->client()->create();
    $subscription = billingHttpActivePremium($buyer);

    actingAs(billingHttpColleague($buyer, $role), 'api')->getJson('/api/billing/me')
        ->assertOk()
        ->assertJsonPath('subscription.id', $subscription->id)
        ->assertJsonPath('balance.unlimited', true);
})->with([UserRole::Admin, UserRole::Accountant, UserRole::Sales, UserRole::Employee]);

test('el segundo client no puede comprar otro Premium si la empresa ya tiene uno activo', function () {
    billingHttpFakeMercadoPago();
    $buyer = User::factory()->client()->create();
    billingHttpActivePremium($buyer);
    $colleague = billingHttpColleague($buyer);

    actingAs($colleague, 'api')->postJson('/api/billing/checkout', ['package' => 'premium'])
        ->assertStatus(409)
        ->assertExactJson(['message' => 'Tu empresa ya tiene una suscripción anual activa.', 'code' => 'SUBSCRIPTION_EXISTS']);

    expect(Subscription::query()->count())->toBe(1)
        ->and(Order::query()->count())->toBe(0);
    Http::assertNothingSent();

    // Paquetes sí puede comprar.
    actingAs($colleague, 'api')->postJson('/api/billing/checkout', ['package' => 'basico'])->assertCreated();
});

test('un checkout de Premium en curso de otro client de la empresa bloquea uno nuevo', function () {
    billingHttpFakeMercadoPago();
    $buyer = User::factory()->client()->create();
    $colleague = billingHttpColleague($buyer);

    actingAs($buyer, 'api')->postJson('/api/billing/checkout', ['package' => 'premium'])->assertCreated();
    $pending = Subscription::query()->sole();

    actingAs($colleague, 'api')->postJson('/api/billing/checkout', ['package' => 'premium'])
        ->assertStatus(409)
        ->assertExactJson([
            'message' => 'Alguien de tu empresa ya está contratando la suscripción anual. Espera a que Mercado Pago confirme el pago.',
            'code' => 'SUBSCRIPTION_PENDING',
        ]);

    expect(Subscription::query()->count())->toBe(1)
        ->and($pending->fresh()->hasStatus(SubscriptionStatusCode::Pending))->toBeTrue()
        ->and(Order::query()->count())->toBe(1);
    Http::assertNotSent(fn (HttpRequest $request): bool => $request->method() === 'PUT');
});

test('un checkout de Premium de otro client abandonado hace más de un día ya no bloquea', function () {
    billingHttpFakeMercadoPago();
    $buyer = User::factory()->client()->create();
    $colleague = billingHttpColleague($buyer);

    actingAs($buyer, 'api')->postJson('/api/billing/checkout', ['package' => 'premium'])->assertCreated();
    $abandoned = Subscription::query()->sole();

    test()->travel(25)->hours();

    actingAs($colleague, 'api')->postJson('/api/billing/checkout', ['package' => 'premium'])->assertCreated();

    expect($abandoned->fresh()->hasStatus(SubscriptionStatusCode::Cancelled))->toBeTrue()
        ->and(Subscription::query()->latest('id')->first()->user_id)->toBe($colleague->id);
    Http::assertSent(fn (HttpRequest $request): bool => $request->method() === 'PUT'
        && $request->url() === 'https://api.mercadopago.com/preapproval/pre-1');
});

test('el plan de una empresa no se ve ni bloquea en otra', function () {
    billingHttpFakeMercadoPago();
    $buyer = User::factory()->client()->create();
    billingHttpActivePremium($buyer);
    billingHttpPaidPackage($buyer);
    $outsider = User::factory()->client()->create();

    actingAs($outsider, 'api')->getJson('/api/billing/me')
        ->assertOk()
        ->assertJsonPath('subscription', null)
        ->assertJsonPath('balance.packages', [])
        ->assertJsonPath('balance.unlimited', false);

    actingAs($outsider, 'api')->postJson('/api/billing/checkout', ['package' => 'premium'])->assertCreated();
    expect(Subscription::query()->where('company_id', $outsider->company_id)->count())->toBe(1);
});

test('un checkout de Premium cancela los preapproval vencidos de toda la empresa', function () {
    billingHttpFakeMercadoPago();
    $buyer = User::factory()->client()->create();
    billingHttpExpiredPremium(billingHttpColleague($buyer), 'pre-colega');

    actingAs($buyer, 'api')->postJson('/api/billing/checkout', ['package' => 'premium'])->assertCreated();

    Http::assertSent(fn (HttpRequest $request): bool => $request->method() === 'PUT'
        && $request->url() === 'https://api.mercadopago.com/preapproval/pre-colega');
});

test('la autorrenovación de la empresa la cambia un client, no otro rol', function () {
    Http::fake(['https://api.mercadopago.com/preapproval/*' => Http::response(['status' => 'paused'])]);
    $buyer = User::factory()->client()->create();
    $subscription = billingHttpActivePremium($buyer);

    actingAs(billingHttpColleague($buyer, UserRole::Accountant), 'api')
        ->patchJson('/api/billing/subscription/auto-renew', ['enabled' => false])
        ->assertForbidden()
        ->assertJsonPath('code', 'ROLE_NOT_ALLOWED');
    expect($subscription->fresh()->auto_renew)->toBeTrue();

    actingAs(billingHttpColleague($buyer), 'api')
        ->patchJson('/api/billing/subscription/auto-renew', ['enabled' => false])
        ->assertOk()
        ->assertJsonPath('subscription.auto_renew', false);
});

test('si Mercado Pago rechaza el checkout, el log dice su código y su mensaje sin el token', function () {
    Log::spy();
    Http::fake(['https://api.mercadopago.com/checkout/preferences' => Http::response([
        'message' => 'auto_return invalid. back_url.success must be defined',
        'error' => 'invalid_auto_return',
        'status' => 400,
        'cause' => [['code' => 'invalid_auto_return', 'description' => 'back_url.success must be defined']],
    ], 400)]);
    $client = User::factory()->client()->create();

    actingAs($client, 'api')->postJson('/api/billing/checkout', ['package' => 'basico'])
        ->assertStatus(503)
        ->assertJsonPath('code', 'PAYMENT_PROVIDER_ERROR');

    Log::shouldHaveReceived('warning')->once()->with('billing.mercadopago_checkout_failed', Mockery::on(
        fn (array $context): bool => $context['order_id'] === Order::query()->sole()->id
            && $context['provider_status'] === 400
            && $context['provider_error'] === 'invalid_auto_return'
            && $context['provider_message'] === 'auto_return invalid. back_url.success must be defined'
            && $context['provider_causes'] === ['back_url.success must be defined']
            && ! str_contains(json_encode($context), 'TEST-token'),
    ));
});

// --- regreso automático (auto_return) ---------------------------------------

/** Cuerpo de POST /checkout/preferences que recibió Mercado Pago (simulado). */
function billingHttpSentPreference(): array
{
    $sent = Http::recorded(fn (HttpRequest $request): bool => $request->url() === 'https://api.mercadopago.com/checkout/preferences');
    expect($sent)->toHaveCount(1);

    return $sent->first()[0]->data();
}

test('con back_url https la preferencia pide el regreso automático tras un pago aprobado', function () {
    billingHttpFakeMercadoPago();
    $client = User::factory()->client()->create();

    actingAs($client, 'api')->postJson('/api/billing/checkout', ['package' => 'basico'])->assertCreated();

    expect(billingHttpSentPreference())
        ->toHaveKey('auto_return', 'approved')
        ->and(billingHttpSentPreference()['back_urls']['success'])->toBe('https://app.facturapro.test/billing');
});

test('con back_url local (http) la preferencia no pide regreso automático, que Mercado Pago rechaza', function (string $backUrl) {
    config(['services.mercadopago.back_url' => $backUrl]);
    billingHttpFakeMercadoPago();
    $client = User::factory()->client()->create();

    actingAs($client, 'api')->postJson('/api/billing/checkout', ['package' => 'basico'])->assertCreated();

    $preference = billingHttpSentPreference();
    expect($preference)->not->toHaveKey('auto_return')
        ->and($preference['back_urls'])->toBe(['success' => $backUrl, 'pending' => $backUrl, 'failure' => $backUrl]);
})->with([
    'localhost' => 'http://localhost:3000/pages/subscriptions/success',
    '127.0.0.1' => 'http://127.0.0.1:3000/pages/subscriptions/success',
]);
