<?php

use App\Enums\InvoiceStatus;
use App\Enums\Permission;
use App\Enums\QuoteStatus;
use App\Enums\SaleStatus;
use App\Enums\UserRole;
use App\Models\Client;
use App\Models\Company;
use App\Models\Employe;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Payment;
use App\Models\Product;
use App\Models\Quote;
use App\Models\Sale;
use App\Models\User;
use App\Policies\CompanyPolicy;
use App\Policies\InvoicePolicy;
use App\Policies\PaymentPolicy;
use App\Services\Billing\InvoicePacReadinessService;

use function Pest\Laravel\actingAs;

/*
 * Rol Client (registro de clientes): es el dueño de su empresa y la
 * gestiona. Puede capturar productos, clientes, empleados, cotizaciones,
 * ventas y facturas, y timbrar, cancelar y enviar sus CFDI. NO puede:
 * administrar usuarios, registrar pagos ni emitir REP (payments.*), usar
 * PPD (hasta que exista la pantalla del REP) ni tocar datos de otra empresa.
 */
function clientRoleSetup(): array
{
    $company = Company::factory()->create();

    return [
        $company,
        User::factory()->client()->create(['company_id' => $company->id]),
        User::factory()->create(['company_id' => $company->id, 'role' => UserRole::Admin]),
    ];
}

/** @return list<string> */
function clientRoleExpectedPermissions(): array
{
    return array_values(array_map(
        fn (Permission $p): string => $p->value,
        array_filter(
            Permission::cases(),
            fn (Permission $p): bool => $p !== Permission::UsersManage && ! str_starts_with($p->value, 'payments.'),
        ),
    ));
}

function clientRoleEmployeePayload(): array
{
    return [
        'email' => 'empleado'.uniqid().'@example.com',
        'nombre' => 'Juan',
        'apellido_paterno' => 'Pérez',
        'apellido_materno' => 'López',
        'curp' => strtoupper(substr(uniqid('C'), 0, 18)),
        'rfc' => strtoupper(substr(uniqid('R'), 0, 13)),
        'calle' => 'Calle 1',
        'colonia' => 'Centro',
        'no_exterior' => '10',
        'codigo_postal' => '12345',
        'localidad' => 'Localidad',
        'municipio' => 'Municipio',
        'estado' => 'CDMX',
        'grupo' => 'Grupo 1',
        'sucursal' => 'Matriz',
        'salario_diario' => 500,
        'contrato' => 'Indeterminado',
        'regimen_contratacion' => '02',
        'tipo_jornada' => '01',
        'periodidad_pago' => '05',
        'departamento' => 'Ventas',
        'puesto' => 'Vendedor',
        'no_empleado' => strtoupper(uniqid('EMP', false)),
        'seguro_social' => (string) random_int(10000000000, 99999999999),
    ];
}

/** @return array{Company, User, Sale} venta en borrador con una línea */
function clientRoleDraftSale(array $company = [], array $sale = []): array
{
    $company = Company::factory()->create($company);
    $user = User::factory()->client()->create(['company_id' => $company->id]);
    $customer = Client::factory()->create(['company_id' => $company->id]);
    $product = Product::factory()->create(['company_id' => $company->id, 'clave_unidad' => 'H87']);

    $created = actingAs($user, 'api')->postJson('/api/sales', ['client_id' => $customer->id, ...$sale])->assertCreated()->json();
    actingAs($user, 'api')->postJson("/api/sales/{$created['id']}/items", ['product_id' => $product->id, 'quantity' => 1])->assertCreated();

    return [$company, $user, Sale::withoutGlobalScopes()->findOrFail($created['id'])];
}

test('un Client puede consultar productos y clientes', function () {
    [$company, $client] = clientRoleSetup();
    Product::factory()->count(2)->create(['company_id' => $company->id]);
    $customer = Client::factory()->create(['company_id' => $company->id]);

    actingAs($client, 'api')->getJson('/api/products')->assertOk()->assertJsonCount(2);
    actingAs($client, 'api')->getJson('/api/clients')->assertOk();
    actingAs($client, 'api')->getJson("/api/clients/{$customer->id}")->assertOk();
});

test('un Client crea, edita y borra productos de su empresa', function () {
    [$company, $client] = clientRoleSetup();
    $product = Product::factory()->create(['company_id' => $company->id, 'name' => 'Original']);
    $payload = [
        'name' => 'Asesoría', 'descripcion' => 'Honorarios', 'precio_unitario' => 1000,
        'clave_producto' => '43232408', 'clave_unidad' => 'E48', 'objeto_imp' => '02',
        'taxes' => [['tax' => '002', 'kind' => 'traslado', 'factor' => 'tasa', 'rate' => 0.16]],
    ];

    actingAs($client, 'api')->postJson('/api/products', $payload)->assertCreated();
    actingAs($client, 'api')->putJson("/api/products/{$product->id}", ['name' => 'Cambiado'])->assertOk();
    expect($product->fresh()->name)->toBe('Cambiado');
    actingAs($client, 'api')->deleteJson("/api/products/{$product->id}")->assertOk();
});

test('un Client crea, edita y borra clientes de su empresa', function () {
    [$company, $client] = clientRoleSetup();
    $customer = Client::factory()->create(['company_id' => $company->id, 'name' => 'Original']);
    $payload = [
        'name' => 'Cliente nuevo', 'email' => 'cliente.nuevo@example.com', 'rfc' => 'CCC010101AAA',
        'codigo_postal' => '12345', 'regimen_fiscal' => '601', 'uso_cfdi' => 'G03',
        'calle' => 'Calle 1', 'no_exterior' => '1', 'colonia' => 'Centro', 'localidad' => 'Loc',
        'municipio' => 'Mun', 'estado' => 'CDMX', 'pais' => 'México',
    ];

    actingAs($client, 'api')->postJson('/api/clients', $payload)->assertCreated();
    actingAs($client, 'api')->putJson("/api/clients/{$customer->id}", ['name' => 'Cambiado'])->assertOk();
    expect($customer->fresh()->name)->toBe('Cambiado');
    actingAs($client, 'api')->deleteJson("/api/clients/{$customer->id}")->assertNoContent();
});

test('un Client crea, edita y borra empleados de su empresa', function () {
    [$company, $client] = clientRoleSetup();
    $employe = Employe::factory()->create(['company_id' => $company->id, 'nombre' => 'Original']);

    actingAs($client, 'api')->postJson('/api/employees', clientRoleEmployeePayload())->assertCreated();
    actingAs($client, 'api')->putJson("/api/employees/{$employe->id}", ['nombre' => 'Cambiado'])->assertOk();
    expect($employe->fresh()->nombre)->toBe('Cambiado');
    actingAs($client, 'api')->deleteJson("/api/employees/{$employe->id}")->assertSuccessful();
});

test('un Client crea, edita y borra ventas de su empresa', function () {
    [$company, $client] = clientRoleSetup();
    $customer = Client::factory()->create(['company_id' => $company->id]);
    $sale = Sale::factory()->create(['company_id' => $company->id, 'client_id' => $customer->id, 'status' => SaleStatus::Draft, 'notes' => 'Original']);

    actingAs($client, 'api')->postJson('/api/sales', ['client_id' => $customer->id, 'payment_form' => '03', 'payment_method' => 'PUE'])->assertCreated();
    actingAs($client, 'api')->putJson("/api/sales/{$sale->id}", ['notes' => 'Cambiado'])->assertOk();
    expect($sale->fresh()->notes)->toBe('Cambiado');
    actingAs($client, 'api')->deleteJson("/api/sales/{$sale->id}")->assertNoContent();
});

test('un Client crea, edita, envía y borra cotizaciones de su empresa', function () {
    [$company, $client] = clientRoleSetup();
    $customer = Client::factory()->create(['company_id' => $company->id]);
    $quote = Quote::factory()->create(['company_id' => $company->id, 'client_id' => $customer->id, 'status' => QuoteStatus::Draft, 'notes' => 'Original']);

    actingAs($client, 'api')->postJson('/api/quotes', ['client_id' => $customer->id])->assertCreated();
    actingAs($client, 'api')->putJson("/api/quotes/{$quote->id}", ['notes' => 'Cambiado'])->assertOk();
    expect($quote->fresh()->notes)->toBe('Cambiado');
    actingAs($client, 'api')->deleteJson("/api/quotes/{$quote->id}")->assertNoContent();
});

test('un Client edita y borra facturas de su empresa', function () {
    [$company, $client] = clientRoleSetup();
    $sale = Sale::factory()->create(['company_id' => $company->id, 'status' => SaleStatus::Draft]);
    $invoice = Invoice::factory()->create(['company_id' => $company->id, 'status' => InvoiceStatus::Draft, 'notes' => 'Original']);

    actingAs($client, 'api')->getJson("/api/invoices/{$invoice->id}")->assertOk();
    // Pasa la autorización: la venta en Draft no es facturable (422 de negocio, no 403).
    actingAs($client, 'api')->postJson('/api/invoices', ['sale_id' => $sale->id])->assertUnprocessable();
    actingAs($client, 'api')->putJson("/api/invoices/{$invoice->id}", ['notes' => 'Cambiado'])->assertOk();
    expect($invoice->fresh()->notes)->toBe('Cambiado');
    actingAs($client, 'api')->deleteJson("/api/invoices/{$invoice->id}")->assertNoContent();
});

test('las listas fijas de InvoicePolicy incluyen al Client de la misma empresa', function (string $ability) {
    [$company, $client] = clientRoleSetup();
    $invoice = Invoice::factory()->create(['company_id' => $company->id, 'pac_external_id' => 'inv_123']);
    $other = Invoice::factory()->create(['company_id' => Company::factory()->create()->id, 'pac_external_id' => 'inv_456']);
    $policy = app(InvoicePolicy::class);

    expect($policy->{$ability}($client, $invoice))->toBeTrue()
        ->and($policy->{$ability}($client, $other))->toBeFalse();
})->with(['reconcilePac', 'issuePac', 'issueBusiness', 'cancelBusiness', 'managePacArtifacts', 'cancelPac', 'sendEmail', 'editEmailRecipients']);

test('Ventas y Empleado conservan sus límites en InvoicePolicy', function () {
    $company = Company::factory()->create();
    $invoice = Invoice::factory()->create(['company_id' => $company->id]);
    $sales = User::factory()->create(['company_id' => $company->id, 'role' => UserRole::Sales]);
    $employee = User::factory()->create(['company_id' => $company->id, 'role' => UserRole::Employee]);
    $policy = app(InvoicePolicy::class);

    expect($policy->issuePac($sales, $invoice))->toBeFalse()
        ->and($policy->sendEmail($sales, $invoice))->toBeTrue()
        ->and($policy->issuePac($employee, $invoice))->toBeFalse()
        ->and($policy->sendEmail($employee, $invoice))->toBeFalse();
});

test('CompanyPolicy: el Client consulta y modifica los datos fiscales de su empresa, no los de otra', function () {
    [$company, $client] = clientRoleSetup();
    $other = Company::factory()->create();
    $policy = app(CompanyPolicy::class);

    expect($policy->viewFiscal($client, $company))->toBeTrue()
        ->and($policy->updateFiscal($client, $company))->toBeTrue()
        ->and($policy->viewFiscal($client, $other))->toBeFalse()
        ->and($policy->updateFiscal($client, $other))->toBeFalse();

    actingAs($client, 'api')->getJson('/api/company/fiscal')
        ->assertOk()
        ->assertJsonPath('legal_name', $company->legal_name)
        ->assertJsonPath('can_edit', true);
});

test('un Client NO puede administrar usuarios', function () {
    [$company, $client, $admin] = clientRoleSetup();
    $teammate = User::factory()->create(['company_id' => $company->id, 'role' => UserRole::Sales, 'name' => 'Original']);

    actingAs($client, 'api')->postJson('/api/users', [
        'name' => 'Nuevo', 'email' => 'nuevo@example.com',
        'password' => 'contraseña-segura-1', 'password_confirmation' => 'contraseña-segura-1',
        'role' => UserRole::Admin->value,
    ])->assertForbidden();
    actingAs($client, 'api')->putJson("/api/users/{$teammate->id}", ['name' => 'Cambiado'])->assertForbidden();
    actingAs($client, 'api')->deleteJson("/api/users/{$teammate->id}")->assertForbidden();
    actingAs($client, 'api')->postJson("/api/users/{$teammate->id}/sessions/revoke")->assertForbidden();
    actingAs($client, 'api')->patchJson("/api/users/{$admin->id}/must-change-password", ['must_change_password' => true])->assertForbidden();

    expect($teammate->fresh()->name)->toBe('Original')
        ->and(User::query()->where('email', 'nuevo@example.com')->exists())->toBeFalse();
});

test('un Client NO puede registrar pagos ni emitir REP', function () {
    [$company, $client] = clientRoleSetup();
    $invoice = Invoice::factory()->create(['company_id' => $company->id, 'status' => 'issued', 'payment_method' => 'PPD', 'payment_form' => '99', 'total' => 1000]);

    actingAs($client, 'api')->getJson('/api/payments')->assertForbidden();
    actingAs($client, 'api')->getJson('/api/payments/receivable-invoices')->assertForbidden();
    // POST /api/payments valida antes de autorizar; la regla es PaymentPolicy.
    expect(app(PaymentPolicy::class)->create($client))->toBeFalse()
        ->and(app(PaymentPolicy::class)->viewAny($client))->toBeFalse()
        ->and(Payment::withoutGlobalScopes()->where('company_id', $company->id)->count())->toBe(0);
});

test('un Client NO puede guardar una venta PPD: 422 CLIENT_PPD_NOT_AVAILABLE', function () {
    [$company, $client, $admin] = clientRoleSetup();
    $customer = Client::factory()->create(['company_id' => $company->id]);

    actingAs($client, 'api')
        ->postJson('/api/sales', ['client_id' => $customer->id, 'payment_form' => '99', 'payment_method' => 'PPD'])
        ->assertUnprocessable()
        ->assertJsonPath('code', 'CLIENT_PPD_NOT_AVAILABLE')
        ->assertJsonValidationErrors(['payment_method']);

    $sale = actingAs($client, 'api')
        ->postJson('/api/sales', ['client_id' => $customer->id, 'payment_form' => '03', 'payment_method' => 'PUE'])
        ->assertCreated()->json();

    actingAs($client, 'api')
        ->putJson("/api/sales/{$sale['id']}", ['payment_form' => '99', 'payment_method' => 'PPD'])
        ->assertUnprocessable()
        ->assertJsonPath('code', 'CLIENT_PPD_NOT_AVAILABLE');

    expect(Sale::withoutGlobalScopes()->findOrFail($sale['id'])->payment_method)->toBe('PUE');

    // Admin y Contador siguen igual.
    actingAs($admin, 'api')
        ->putJson("/api/sales/{$sale['id']}", ['payment_form' => '99', 'payment_method' => 'PPD'])
        ->assertOk()
        ->assertJsonPath('payment_method', 'PPD');
});

test('readiness de venta: el Client recibe CLIENT_PPD_NOT_AVAILABLE con PPD propio o heredado', function (array $company, array $saleData) {
    [$companyModel, $client, $sale] = clientRoleDraftSale($company, ['payment_form' => '03', 'payment_method' => 'PUE']);
    $sale->forceFill($saleData)->save();
    $admin = User::factory()->create(['company_id' => $companyModel->id, 'role' => UserRole::Admin]);

    $clientCodes = collect(actingAs($client, 'api')->getJson("/api/sales/{$sale->id}/billing-readiness")->assertOk()->json('errors'))->pluck('code');
    $adminCodes = collect(actingAs($admin, 'api')->getJson("/api/sales/{$sale->id}/billing-readiness")->assertOk()->json('errors'))->pluck('code');

    expect($clientCodes)->toContain('CLIENT_PPD_NOT_AVAILABLE')
        ->and($adminCodes)->not->toContain('CLIENT_PPD_NOT_AVAILABLE');
})->with([
    'PPD en la venta' => [[], ['payment_form' => '99', 'payment_method' => 'PPD']],
    'PPD heredado de la empresa' => [['default_payment_form' => '99', 'default_payment_method' => 'PPD'], ['payment_form' => null, 'payment_method' => null]],
]);

test('readiness de emisión: el Client recibe CLIENT_PPD_NOT_AVAILABLE con una factura PPD', function () {
    [$company, $client, $admin] = clientRoleSetup();
    $invoice = Invoice::factory()->create(['company_id' => $company->id, 'payment_form' => '99', 'payment_method' => 'PPD']);
    InvoiceItem::factory()->create(['invoice_id' => $invoice->id]);

    $this->actingAs($client, 'api');
    $clientCodes = collect(app(InvoicePacReadinessService::class)->evaluate($invoice->fresh(['items']))['errors'])->pluck('code');

    $this->actingAs($admin, 'api');
    $adminCodes = collect(app(InvoicePacReadinessService::class)->evaluate($invoice->fresh(['items']))['errors'])->pluck('code');

    expect($clientCodes)->toContain('CLIENT_PPD_NOT_AVAILABLE')
        ->and($adminCodes)->not->toContain('CLIENT_PPD_NOT_AVAILABLE');
});

test('un Client NO puede tocar datos de otra empresa', function () {
    [, $client] = clientRoleSetup();
    $other = Company::factory()->create();
    $product = Product::factory()->create(['company_id' => $other->id, 'name' => 'Ajeno']);
    $customer = Client::factory()->create(['company_id' => $other->id, 'name' => 'Ajeno']);
    $employe = Employe::factory()->create(['company_id' => $other->id, 'nombre' => 'Ajeno']);
    $sale = Sale::factory()->create(['company_id' => $other->id, 'status' => SaleStatus::Draft, 'notes' => 'Ajeno']);
    $quote = Quote::factory()->create(['company_id' => $other->id, 'status' => QuoteStatus::Draft, 'notes' => 'Ajeno']);
    $invoice = Invoice::factory()->create(['company_id' => $other->id, 'status' => InvoiceStatus::Draft, 'notes' => 'Ajeno']);
    $otherUser = User::factory()->create(['company_id' => $other->id, 'name' => 'Ajeno']);

    actingAs($client, 'api')->putJson("/api/products/{$product->id}", ['name' => 'X'])->assertNotFound();
    actingAs($client, 'api')->deleteJson("/api/products/{$product->id}")->assertNotFound();
    actingAs($client, 'api')->putJson("/api/clients/{$customer->id}", ['name' => 'X'])->assertNotFound();
    actingAs($client, 'api')->putJson("/api/employees/{$employe->id}", ['nombre' => 'X'])->assertNotFound();
    actingAs($client, 'api')->putJson("/api/sales/{$sale->id}", ['notes' => 'X'])->assertNotFound();
    actingAs($client, 'api')->deleteJson("/api/sales/{$sale->id}")->assertNotFound();
    actingAs($client, 'api')->putJson("/api/quotes/{$quote->id}", ['notes' => 'X'])->assertNotFound();
    actingAs($client, 'api')->putJson("/api/invoices/{$invoice->id}", ['notes' => 'X'])->assertNotFound();
    actingAs($client, 'api')->deleteJson("/api/invoices/{$invoice->id}")->assertNotFound();
    expect(actingAs($client, 'api')->postJson("/api/invoices/{$invoice->id}/pac/issue", ['confirm' => true])->status())->toBeIn([403, 404]);
    expect(actingAs($client, 'api')->putJson("/api/users/{$otherUser->id}", ['name' => 'X'])->status())->toBeIn([403, 404]);

    expect($product->fresh()->name)->toBe('Ajeno')
        ->and($customer->fresh()->name)->toBe('Ajeno')
        ->and($employe->fresh()->nombre)->toBe('Ajeno')
        ->and($sale->fresh()->notes)->toBe('Ajeno')
        ->and($quote->fresh()->notes)->toBe('Ajeno')
        ->and($invoice->fresh()->notes)->toBe('Ajeno')
        ->and($otherUser->fresh()->name)->toBe('Ajeno');
});

test('un Admin puede crear un usuario con role=client', function () {
    [, , $admin] = clientRoleSetup();

    $response = actingAs($admin, 'api')->postJson('/api/users', [
        'name' => 'Cliente portal',
        'email' => 'cliente.portal@example.com',
        'password' => 'contraseña-segura-1',
        'password_confirmation' => 'contraseña-segura-1',
        'role' => UserRole::Client->value,
    ]);

    $response->assertCreated()->assertJsonPath('user.role', 'client');
    expect(User::query()->findOrFail($response->json('user.id'))->role)->toBe(UserRole::Client);
});

test('GET /api/roles devuelve los 5 roles con etiqueta y permisos', function () {
    [, $client] = clientRoleSetup();

    $roles = actingAs($client, 'api')->getJson('/api/roles')->assertOk()->json('data');
    $clientPermissions = collect($roles)->firstWhere('value', 'client')['permissions'];
    sort($clientPermissions);
    $expected = clientRoleExpectedPermissions();
    sort($expected);

    expect(array_column($roles, 'value'))->toBe(['admin', 'accountant', 'sales', 'employee', 'client'])
        ->and(array_column($roles, 'label'))->toBe(['Administrador', 'Contador', 'Ventas', 'Empleado', 'Cliente'])
        ->and($clientPermissions)->toBe($expected);
});

test('GET /api/roles/me devuelve el rol y los permisos del usuario actual', function () {
    [, $client, $admin] = clientRoleSetup();

    $me = actingAs($client, 'api')->getJson('/api/roles/me')
        ->assertOk()
        ->assertExactJson(['role' => 'client', 'label' => 'Cliente', 'permissions' => clientRoleExpectedPermissions()]);

    // Pagos (REP) solo para Admin y Accountant (igual que PaymentPolicy).
    expect(collect($me->json('permissions'))->filter(fn (string $p): bool => str_starts_with($p, 'payments.')))->toBeEmpty()
        ->and($me->json('permissions'))->not->toContain('users.manage');

    actingAs($admin, 'api')->getJson('/api/roles/me')
        ->assertOk()
        ->assertJsonPath('role', 'admin')
        ->assertJsonCount(count(Permission::cases()), 'permissions');
});
