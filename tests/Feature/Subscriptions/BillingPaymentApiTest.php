<?php

use App\Enums\OrderKind;
use App\Enums\OrderStatus;
use App\Enums\UserRole;
use App\Models\Order;
use App\Models\OrderPayment;
use App\Models\Package;
use App\Models\User;
use App\Services\Payments\PaymentService;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\getJson;

/*
 * GET /api/billing/payment-methods, /api/billing/payments y
 * /api/billing/payments/{id}: pagos de Mercado Pago (tabla payment), solo
 * lectura. Los pagos se registran con PaymentService, como lo hace el webhook.
 */

function billingPaymentOrder(User $user, string $code = 'basico'): Order
{
    $package = Package::query()->where('code', $code)->sole();

    return Order::create([
        'user_id' => $user->id,
        'company_id' => $user->company_id,
        'package_id' => $package->id,
        'kind' => OrderKind::Package,
        'status' => OrderStatus::Pending,
        'amount' => $package->price,
        'currency' => $package->currency,
    ]);
}

function billingPaymentRecord(Order $order, int $mpId, array $overrides = []): OrderPayment
{
    return app(PaymentService::class)->recordMercadoPagoPayment(array_merge([
        'id' => $mpId,
        'status' => 'approved',
        'payment_type_id' => 'credit_card',
        'transaction_amount' => (float) $order->amount,
        'currency_id' => 'MXN',
        'authorization_code' => 'AUTH01',
        'date_approved' => '2026-12-01T10:00:00.000-06:00',
        'card' => ['first_six_digits' => '450995', 'last_four_digits' => '3704', 'cardholder' => ['name' => 'APRO']],
        'payer' => ['email' => 'cliente@example.com'],
    ], $overrides), $order);
}

function billingPaymentUser(UserRole $role, ?int $companyId = null): User
{
    return User::factory()->create(array_filter([
        'role' => $role,
        'company_id' => $companyId,
    ]));
}

// --- métodos --------------------------------------------------------------

test('las rutas de pagos de Mercado Pago piden autenticación', function (string $url) {
    getJson($url)->assertUnauthorized();
})->with(['/api/billing/payment-methods', '/api/billing/payments', '/api/billing/payments/1']);

test('cualquier usuario autenticado ve los métodos de pago registrados', function (UserRole $role) {
    $expected = app(PaymentService::class)->availableMethods();

    actingAs(billingPaymentUser($role), 'api')->getJson('/api/billing/payment-methods')
        ->assertOk()
        ->assertExactJson(['data' => $expected]);

    expect(array_column($expected, 'type'))->toBe(['credit_card', 'debit_card', 'ticket', 'bank_transfer', 'account_money']);
})->with(fn () => array_map(fn (UserRole $role) => [$role], UserRole::cases()));

// --- índice ---------------------------------------------------------------

test('un client solo ve sus propios pagos', function () {
    $client = User::factory()->client()->create();
    $neighbor = User::factory()->client()->create(['company_id' => $client->company_id]);
    $mine = billingPaymentRecord(billingPaymentOrder($client), 1001);
    billingPaymentRecord(billingPaymentOrder($neighbor), 1002);

    actingAs($client, 'api')->getJson('/api/billing/payments')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $mine->id)
        ->assertJsonPath('data.0.mp_payment_id', '1001')
        ->assertJsonPath('data.0.type', 'credit_card')
        ->assertJsonPath('data.0.type_label', 'Tarjeta de crédito')
        ->assertJsonPath('data.0.status', 'approved')
        ->assertJsonPath('data.0.card_numbers', '**** 3704')
        ->assertJsonPath('data.0.total', '50.0000')
        ->assertJsonPath('data.0.orders.0.kind', 'package')
        ->assertJsonPath('data.0.orders.0.package', 'Básico')
        ->assertJsonMissingPath('data.0.response');
});

test('admin y contador ven los pagos de su empresa y no los de otra', function (UserRole $role) {
    $client = User::factory()->client()->create();
    $otherCompanyClient = User::factory()->client()->create();
    $ours = billingPaymentRecord(billingPaymentOrder($client), 1001);
    billingPaymentRecord(billingPaymentOrder($otherCompanyClient), 1002);

    actingAs(billingPaymentUser($role, $client->company_id), 'api')->getJson('/api/billing/payments')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $ours->id)
        ->assertJsonPath('meta.total', 1);
})->with([
    'admin' => [UserRole::Admin],
    'contador' => [UserRole::Accountant],
]);

test('ventas y empleado no ven pagos de Mercado Pago', function (UserRole $role) {
    $client = User::factory()->client()->create();
    $payment = billingPaymentRecord(billingPaymentOrder($client), 1001);
    $user = billingPaymentUser($role, $client->company_id);

    actingAs($user, 'api')->getJson('/api/billing/payments')->assertForbidden();
    actingAs($user, 'api')->getJson("/api/billing/payments/{$payment->id}")->assertForbidden();
})->with([
    'ventas' => [UserRole::Sales],
    'empleado' => [UserRole::Employee],
]);

test('el índice pagina y valida per_page', function () {
    $client = User::factory()->client()->create();
    foreach (range(1, 12) as $i) {
        billingPaymentRecord(billingPaymentOrder($client), 2000 + $i);
    }

    actingAs($client, 'api')->getJson('/api/billing/payments?per_page=10')
        ->assertOk()
        ->assertJsonCount(10, 'data')
        ->assertJsonPath('meta.total', 12);
    actingAs($client, 'api')->getJson('/api/billing/payments?per_page=7')
        ->assertUnprocessable()
        ->assertJsonValidationErrors('per_page');
});

// --- detalle --------------------------------------------------------------

test('un client ve el detalle de su pago con tipo, estado y órdenes, sin response', function () {
    $client = User::factory()->client()->create();
    $order = billingPaymentOrder($client, 'empresario');
    $payment = billingPaymentRecord($order, 1001);

    $response = actingAs($client, 'api')->getJson("/api/billing/payments/{$payment->id}")
        ->assertOk()
        ->assertJsonPath('id', $payment->id)
        ->assertJsonPath('type', 'credit_card')
        ->assertJsonPath('status', 'approved')
        ->assertJsonPath('card_name', 'APRO')
        ->assertJsonPath('authorization_code', 'AUTH01')
        ->assertJsonPath('subtotal', '155.1724')
        ->assertJsonPath('iva', '24.8276')
        ->assertJsonPath('total', '180.0000')
        ->assertJsonPath('orders.0.id', $order->id)
        ->assertJsonPath('orders.0.package', 'Empresario')
        ->assertJsonMissingPath('response');

    expect($response->getContent())->not->toContain('450995')
        ->and($response->getContent())->not->toContain('cliente@example.com');
});

test('un client no ve el pago de otro client: 404', function () {
    $client = User::factory()->client()->create();
    $neighbor = User::factory()->client()->create(['company_id' => $client->company_id]);
    $theirs = billingPaymentRecord(billingPaymentOrder($neighbor), 1002);

    actingAs($client, 'api')->getJson("/api/billing/payments/{$theirs->id}")->assertNotFound();
});

test('un admin no ve el pago de otra empresa: 404', function () {
    $otherCompanyClient = User::factory()->client()->create();
    $theirs = billingPaymentRecord(billingPaymentOrder($otherCompanyClient), 1002);
    $admin = billingPaymentUser(UserRole::Admin, User::factory()->client()->create()->company_id);

    actingAs($admin, 'api')->getJson("/api/billing/payments/{$theirs->id}")->assertNotFound();
});

test('un admin ve el detalle de un pago de su empresa', function () {
    $client = User::factory()->client()->create();
    $payment = billingPaymentRecord(billingPaymentOrder($client), 1001);

    actingAs(billingPaymentUser(UserRole::Admin, $client->company_id), 'api')
        ->getJson("/api/billing/payments/{$payment->id}")
        ->assertOk()
        ->assertJsonPath('id', $payment->id);
});

test('un pago inexistente responde 404', function () {
    actingAs(User::factory()->client()->create(), 'api')->getJson('/api/billing/payments/999999')->assertNotFound();
});
