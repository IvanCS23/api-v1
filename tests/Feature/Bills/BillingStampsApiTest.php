<?php

use App\Enums\BillStatusKey;
use App\Enums\InvoiceStatus;
use App\Enums\UserRole;
use App\Models\Bill;
use App\Models\Company;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\User;
use App\Services\Bills\BillService;
use App\Support\Tenant\CurrentTenant;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\CreatesContractedPlans;

/*
 * FAC-21 por la API real de emisión, con Facturapi falseado (cero llamadas
 * reales: Http::preventStrayRequests en Pest.php).
 *
 * - Emitir = POST /api/invoices/{id}/operations/issue (orquestada) o
 *   /pac/issue (técnica). Crear la factura (POST /invoices) no timbra.
 * - El saldo es de la empresa: el plan lo compra el usuario Client y emite
 *   cualquier usuario de la empresa con invoices.manage.
 */

uses(CreatesContractedPlans::class);

const FAC21_UUID = 'CCCCCCCC-1111-4222-8333-444444444444';

beforeEach(function () {
    facturapiOrganizationsFromConfigKey();
    config([
        'services.facturapi.base_url' => 'https://example-pac.test/v2',
        'services.facturapi.test_key' => 'sk_test_FAC21_SECRET',
        'bills.enforce' => true,
        'bills.low_balance_percent' => 20,
    ]);
});

/**
 * Empresa con su Client (dueño del plan), un usuario que emite y una factura.
 *
 * @return array{Company, User, User, Invoice}
 */
function fac21Setup(UserRole $role = UserRole::Admin, InvoiceStatus $status = InvoiceStatus::Ready): array
{
    $company = Company::factory()->create();
    $client = User::factory()->client()->create(['company_id' => $company->id]);
    $issuer = User::factory()->create(['company_id' => $company->id, 'role' => $role]);
    $invoice = fac21Invoice($company, $status);

    return [$company, $client, $issuer, $invoice];
}

function fac21Invoice(Company $company, InvoiceStatus $status = InvoiceStatus::Ready): Invoice
{
    app(CurrentTenant::class)->set($company->id);
    $invoice = Invoice::factory()->create([
        'company_id' => $company->id,
        'status' => $status,
        'subtotal' => 100,
        'tax_total' => 0,
        'total' => 100,
    ]);
    InvoiceItem::factory()->create([
        'company_id' => $company->id,
        'invoice_id' => $invoice->id,
        'subtotal' => 100,
        'total' => 100,
    ]);
    app(CurrentTenant::class)->clear();

    return $invoice->fresh();
}

/** Ya facturó $count veces (bills pending, que consumen saldo). */
function fac21Used(Company $company, int $count): void
{
    for ($i = 0; $i < $count; $i++) {
        app(BillService::class)->reserve($company->id);
    }
}

function fac21Draft(string $id, string $status = 'draft'): array
{
    return ['id' => $id, 'status' => $status, 'livemode' => false, 'is_ready_to_stamp' => true, 'total' => 100];
}

/**
 * Facturapi falso. $stamp decide la respuesta de POST /stamp; $draftStatus
 * (por referencia) la de GET del borrador; $reconcile, la de la consulta
 * de conciliación una vez timbrado.
 */
function fac21Fake(Invoice $invoice, ?Closure $stamp = null, ?string &$draftStatus = 'draft'): string
{
    $draftId = 'inv_fac21_'.$invoice->id;
    $draftStatus ??= 'draft';

    Http::fake(function (Request $request) use ($draftId, $stamp, &$draftStatus) {
        $path = (string) parse_url($request->url(), PHP_URL_PATH);

        if ($request->method() === 'POST' && $path === '/v2/invoices') {
            return Http::response(fac21Draft($draftId));
        }

        if ($request->method() === 'GET' && $path === "/v2/invoices/{$draftId}") {
            return $draftStatus === 'valid'
                ? Http::response(fac21Draft($draftId, 'valid') + ['uuid' => FAC21_UUID, 'stamp' => ['date' => '2026-12-07T12:00:00Z']])
                : Http::response(fac21Draft($draftId, $draftStatus));
        }

        if ($request->method() === 'POST' && $path === "/v2/invoices/{$draftId}/stamp") {
            return $stamp !== null ? $stamp() : Http::response([
                'id' => $draftId,
                'status' => 'valid',
                'livemode' => false,
                'uuid' => FAC21_UUID,
                'stamp' => ['date' => '2026-12-07T12:00:00Z'],
            ]);
        }

        return Http::response([], 599);
    });

    return $draftId;
}

function fac21Issue(User $user, Invoice $invoice, string $route = 'operations/issue')
{
    return test()->actingAs($user, 'api')->postJson("/api/invoices/{$invoice->id}/{$route}", ['confirm' => true]);
}

function fac21Bills(Invoice $invoice): array
{
    return Bill::query()->where('invoice_id', $invoice->id)->orderBy('id')->get()
        ->map(fn (Bill $bill): string => $bill->statusKey()->value)->all();
}

function fac21WithDraft(Invoice $invoice, string $draftId): void
{
    app(CurrentTenant::class)->set($invoice->company_id);
    $invoice->forceFill([
        'pac_provider' => 'facturapi',
        'pac_draft_external_id' => $draftId,
        'pac_draft_status' => 'draft',
        'pac_draft_ready_to_stamp' => true,
    ])->save();
    app(CurrentTenant::class)->clear();
}

// ---- 1. Sin paquete ni suscripción

test('sin paquete ni suscripción emitir responde 403 no_active_plan sin llamar a Facturapi', function (string $route, InvoiceStatus $status) {
    [, , $user, $invoice] = fac21Setup(status: $status);
    fac21Fake($invoice);

    fac21Issue($user, $invoice, $route)
        ->assertForbidden()
        ->assertJsonPath('code', 'no_active_plan')
        ->assertJsonPath('message', 'No tienes un paquete o suscripción vigente para facturar.')
        ->assertJsonPath('stamp_balance.has_plan', false)
        ->assertJsonPath('stamp_balance.remaining', 0);

    Http::assertNothingSent();
    expect(Bill::query()->count())->toBe(0);
    app(CurrentTenant::class)->set($invoice->company_id);
    expect($invoice->fresh()->status)->toBe($status);
})->with([
    'emisión orquestada (ready)' => ['operations/issue', InvoiceStatus::Ready],
    'emisión técnica (issued)' => ['pac/issue', InvoiceStatus::Issued],
]);

test('el rechazo por saldo ocurre antes de consultar el folio en Facturapi', function () {
    config(['billing.cfdi_folio_check' => true]);
    [, , $user, $invoice] = fac21Setup();
    fac21Fake($invoice);

    fac21Issue($user, $invoice)->assertForbidden()->assertJsonPath('code', 'no_active_plan');

    Http::assertNothingSent();
});

// ---- 2. Emitir con paquete o con suscripción

test('emitir con paquete responde 200 y stamp_balance baja en 1', function () {
    [$company, $client, $user, $invoice] = fac21Setup();
    $purchase = $this->givePackage($client, 10);
    fac21Fake($invoice);

    fac21Issue($user, $invoice)
        ->assertOk()
        ->assertJsonPath('status', 'issued')
        ->assertJsonPath('cfdi.uuid', FAC21_UUID)
        ->assertJsonPath('stamp_balance.has_plan', true)
        ->assertJsonPath('stamp_balance.unlimited', false)
        ->assertJsonPath('stamp_balance.total', 10)
        ->assertJsonPath('stamp_balance.remaining', 9)
        ->assertJsonPath('stamp_balance.alert', null);

    $bill = Bill::query()->sole();
    expect($bill->statusKey())->toBe(BillStatusKey::Stamped)
        ->and($bill->cfdi)->toBe(FAC21_UUID)
        ->and($bill->company_id)->toBe($company->id)
        ->and($bill->invoice_id)->toBe($invoice->id)
        ->and($bill->issued_by)->toBe($user->id)
        ->and((int) $bill->packages()->first()->pivot->clients_has_packages_id)->toBe($purchase);
});

test('emitir con suscripción responde unlimited true', function () {
    [, $client, $user, $invoice] = fac21Setup();
    $this->giveSubscription($client);
    fac21Fake($invoice);

    fac21Issue($user, $invoice)
        ->assertOk()
        ->assertJsonPath('stamp_balance.unlimited', true)
        ->assertJsonPath('stamp_balance.remaining', null)
        ->assertJsonPath('stamp_balance.alert', null);

    expect(Bill::query()->sole()->subscriptions()->count())->toBe(1);
});

test('la emisión técnica /pac/issue también descuenta e informa el saldo', function () {
    [, $client, $user, $invoice] = fac21Setup(status: InvoiceStatus::Issued);
    $this->givePackage($client, 10);
    fac21Fake($invoice);

    fac21Issue($user, $invoice, 'pac/issue')
        ->assertOk()
        ->assertJsonPath('stamp_balance.remaining', 9);

    expect(fac21Bills($invoice))->toBe(['stamped']);
});

// ---- 3 y 4. Avisos

test('Básico con 7 usadas: la 8ª responde alert low', function () {
    [$company, $client, $user, $invoice] = fac21Setup();
    $this->givePackage($client, 10);
    fac21Used($company, 7);
    fac21Fake($invoice);

    fac21Issue($user, $invoice)
        ->assertOk()
        ->assertJsonPath('stamp_balance.remaining', 2)
        ->assertJsonPath('stamp_balance.alert', 'low')
        ->assertJsonPath('stamp_balance.alert_message', 'Te quedan pocas facturas en tu paquete.');
});

test('la 10ª responde alert exhausted', function () {
    [$company, $client, $user, $invoice] = fac21Setup();
    $this->givePackage($client, 10);
    fac21Used($company, 9);
    fac21Fake($invoice);

    fac21Issue($user, $invoice)
        ->assertOk()
        ->assertJsonPath('stamp_balance.remaining', 0)
        ->assertJsonPath('stamp_balance.alert', 'exhausted');
});

// ---- 5. Limitación

test('la 11ª responde 403 stamps_exhausted sin llamar a Facturapi y el conteo sigue en 10', function () {
    [$company, $client, $user, $invoice] = fac21Setup();
    $this->givePackage($client, 10);
    fac21Used($company, 10);
    fac21Fake($invoice);

    fac21Issue($user, $invoice)
        ->assertForbidden()
        ->assertJsonPath('code', 'stamps_exhausted')
        ->assertJsonPath('stamp_balance.remaining', 0)
        ->assertJsonPath('stamp_balance.alert', 'exhausted');

    Http::assertNothingSent();
    expect(app(BillService::class)->countFor($company->id))->toBe(10)
        ->and(fac21Bills($invoice))->toBe([]);
});

// ---- 6. Error del PAC

test('un rechazo definitivo del PAC deja el bill failed y el saldo no baja', function () {
    [$company, $client, $user, $invoice] = fac21Setup();
    $this->givePackage($client, 10);
    fac21Fake($invoice, fn () => Http::response(['message' => 'RFC del receptor inválido'], 400));

    fac21Issue($user, $invoice)
        ->assertUnprocessable()
        ->assertJsonPath('code', 'PAC_VALIDATION_FAILED');

    expect(fac21Bills($invoice))->toBe(['failed'])
        ->and(app(BillService::class)->balanceFor($company->id)->remaining)->toBe(10);
});

// ---- 7. Quién emite

test('un usuario de la empresa emite contra el saldo de la empresa', function (UserRole $role) {
    [$company, $client, $user, $invoice] = fac21Setup($role);
    $this->givePackage($client, 10);
    fac21Fake($invoice);

    fac21Issue($user, $invoice)
        ->assertOk()
        ->assertJsonPath('stamp_balance.remaining', 9);

    $bill = Bill::query()->sole();
    expect($bill->company_id)->toBe($company->id)
        ->and($bill->issued_by)->toBe($user->id);
})->with([
    'Admin' => [UserRole::Admin],
    'Accountant' => [UserRole::Accountant],
]);

test('Ventas no emite (InvoicePolicy::issueBusiness) y no aparta timbre aunque haya saldo', function () {
    [$company, $client, $user, $invoice] = fac21Setup(UserRole::Sales);
    $this->givePackage($client, 10);
    fac21Fake($invoice);

    fac21Issue($user, $invoice)->assertForbidden()->assertJsonMissingPath('stamp_balance');

    Http::assertNothingSent();
    expect(Bill::query()->count())->toBe(0)
        ->and(app(BillService::class)->balanceFor($company->id)->remaining)->toBe(10);
});

test('el plan de otra empresa no sirve para emitir', function () {
    [, , $user, $invoice] = fac21Setup();
    $this->givePackage($this->makeClient(), 50);
    fac21Fake($invoice);

    fac21Issue($user, $invoice)->assertForbidden()->assertJsonPath('code', 'no_active_plan');
});

// ---- Reintentos y resultados ambiguos

test('reintento con bill pending no descuenta dos veces', function () {
    [$company, $client, $user, $invoice] = fac21Setup(status: InvoiceStatus::Issued);
    $this->givePackage($client, 10);
    $draftStatus = 'pending';
    $draftId = fac21Fake($invoice, null, $draftStatus);
    fac21WithDraft($invoice, $draftId);

    // El borrador sigue en proceso en el PAC: el timbre queda apartado.
    fac21Issue($user, $invoice, 'pac/issue')->assertConflict();
    expect(fac21Bills($invoice))->toBe(['pending'])
        ->and(app(BillService::class)->balanceFor($company->id)->remaining)->toBe(9);

    $draftStatus = 'draft';
    fac21Issue($user, $invoice, 'pac/issue')
        ->assertOk()
        ->assertJsonPath('stamp_balance.remaining', 9);

    expect(fac21Bills($invoice))->toBe(['stamped']);
});

test('reintento tras un rechazo definitivo descuenta una sola vez', function () {
    [$company, $client, $user, $invoice] = fac21Setup();
    $this->givePackage($client, 10);
    $rejectStamp = true;
    fac21Fake($invoice, function () use (&$rejectStamp, $invoice) {
        return $rejectStamp
            ? Http::response(['message' => 'RFC del receptor inválido'], 400)
            : Http::response([
                'id' => 'inv_fac21_'.$invoice->id,
                'status' => 'valid',
                'livemode' => false,
                'uuid' => FAC21_UUID,
                'stamp' => ['date' => '2026-12-07T12:00:00Z'],
            ]);
    });

    fac21Issue($user, $invoice)->assertUnprocessable();
    expect(app(BillService::class)->balanceFor($company->id)->remaining)->toBe(10);

    $rejectStamp = false;
    fac21Issue($user, $invoice)
        ->assertOk()
        ->assertJsonPath('stamp_balance.remaining', 9);

    expect(fac21Bills($invoice))->toBe(['failed', 'stamped']);
});

test('un timbrado ambiguo deja el bill pending y no libera el timbre', function () {
    [$company, $client, $user, $invoice] = fac21Setup();
    $this->givePackage($client, 10);
    fac21Fake($invoice, fn () => throw new ConnectionException('timeout'));

    fac21Issue($user, $invoice)
        ->assertConflict()
        ->assertJsonPath('code', 'PAC_RECONCILIATION_REQUIRED');

    expect(fac21Bills($invoice))->toBe(['pending'])
        ->and(app(BillService::class)->balanceFor($company->id)->remaining)->toBe(9);

    // Reintentar no aparta otro: la factura está en revisión y se rechaza antes.
    fac21Issue($user, $invoice)->assertConflict();
    expect(fac21Bills($invoice))->toBe(['pending']);
});

test('la conciliación cierra el bill pending según lo que confirme el PAC', function (string $remote, array $expected, int $remaining) {
    [$company, $client, $user, $invoice] = fac21Setup();
    $this->givePackage($client, 10);
    $draftStatus = 'draft';
    fac21Fake($invoice, fn () => throw new ConnectionException('timeout'), $draftStatus);
    fac21Issue($user, $invoice)->assertConflict();

    $draftStatus = $remote;
    $this->actingAs($user, 'api')->postJson("/api/invoices/{$invoice->id}/pac/reconcile")->assertOk();

    expect(fac21Bills($invoice))->toBe($expected)
        ->and(app(BillService::class)->balanceFor($company->id)->remaining)->toBe($remaining);
})->with([
    'el PAC sí timbró' => ['valid', ['stamped'], 9],
    'el borrador sigue sin timbrar' => ['draft', ['failed'], 10],
    'el PAC sigue en proceso' => ['pending', ['pending'], 9],
]);

// ---- Cancelación y "Regresar a lista"

test('cancelar el CFDI deja el bill cancelled y no regresa la factura al paquete', function () {
    [$company, $client, $user, $invoice] = fac21Setup(status: InvoiceStatus::Issued);
    $this->givePackage($client, 10);
    $bills = app(BillService::class);
    $bills->markStamped($bills->reserve($company->id, $invoice->id)->bill, 'BBBBBBBB-1111-4222-8333-444444444444');
    app(CurrentTenant::class)->set($company->id);
    $invoice->forceFill([
        'pac_provider' => 'facturapi',
        'pac_external_id' => 'inv_cancel_'.$invoice->id,
        'cfdi_uuid' => 'BBBBBBBB-1111-4222-8333-444444444444',
        'pac_status' => 'valid',
        'pac_issue_status' => 'succeeded',
        'cancellation_status' => 'none',
    ])->save();
    app(CurrentTenant::class)->clear();
    Http::fake(['*' => Http::response([
        'id' => 'inv_cancel_'.$invoice->id,
        'status' => 'canceled',
        'livemode' => false,
        'uuid' => 'BBBBBBBB-1111-4222-8333-444444444444',
        'cancellation_status' => 'accepted',
    ])]);

    $this->actingAs($user, 'api')
        ->postJson("/api/invoices/{$invoice->id}/operations/cancel", ['confirm' => true, 'motive' => '02'])
        ->assertOk()
        ->assertJsonPath('pac.status', 'canceled');

    expect(fac21Bills($invoice))->toBe(['cancelled'])
        ->and($bills->balanceFor($company->id)->remaining)->toBe(9);
});

test('regresar a lista libera un timbre que siguiera apartado', function () {
    [$company, $client, $user, $invoice] = fac21Setup(status: InvoiceStatus::Issued);
    $this->givePackage($client, 10);
    app(BillService::class)->reserve($company->id, $invoice->id);
    Http::fake();

    $this->actingAs($user, 'api')
        ->postJson("/api/invoices/{$invoice->id}/operations/revert-issue", ['confirm' => true])
        ->assertOk()
        ->assertJsonPath('status', 'ready');

    expect(fac21Bills($invoice))->toBe(['failed'])
        ->and(app(BillService::class)->balanceFor($company->id)->remaining)->toBe(10);
    Http::assertNothingSent();
});

// ---- GET /api/billing/stamps y /api/billing/bills

test('GET /billing/stamps da el saldo de la empresa a cualquier rol', function (UserRole $role) {
    [$company, $client] = fac21Setup();
    $this->givePackage($client, 10);
    fac21Used($company, 8);
    $user = User::factory()->create(['company_id' => $company->id, 'role' => $role]);

    $this->actingAs($user, 'api')->getJson('/api/billing/stamps')
        ->assertOk()
        ->assertJsonPath('stamp_balance.has_plan', true)
        ->assertJsonPath('stamp_balance.total', 10)
        ->assertJsonPath('stamp_balance.remaining', 2)
        ->assertJsonPath('stamp_balance.alert', 'low');
})->with(fn () => array_map(fn (UserRole $role) => [$role], UserRole::cases()));

test('GET /billing/stamps no mezcla el saldo de otra empresa', function () {
    [, , $user] = fac21Setup();
    $this->givePackage($this->makeClient(), 50);

    $this->actingAs($user, 'api')->getJson('/api/billing/stamps')
        ->assertOk()
        ->assertJsonPath('stamp_balance.has_plan', false)
        ->assertJsonPath('stamp_balance.remaining', 0);
});

test('GET /billing/bills pagina el historial de la empresa con count y sin file_location', function () {
    [$company, $client, $user, $invoice] = fac21Setup();
    $this->givePackage($client, 10);
    $bills = app(BillService::class);
    $stamped = $bills->markStamped($bills->reserve($company->id, $invoice->id, $user->id)->bill, FAC21_UUID, 'cfdi/secret/path.xml', 'path.xml');
    $bills->markFailed($bills->reserve($company->id)->bill);
    $bills->reserve($company->id);
    // De otra empresa: no aparece.
    $other = $this->makeClient();
    $this->givePackage($other, 10);
    $bills->reserve($other->company_id);

    $response = $this->actingAs($user, 'api')->getJson('/api/billing/bills?per_page=10')
        ->assertOk()
        ->assertJsonPath('count', 2)
        ->assertJsonPath('meta.total', 3)
        ->assertJsonCount(3, 'data')
        ->assertJsonPath('data.2.id', $stamped->id)
        ->assertJsonPath('data.2.status', 'stamped')
        ->assertJsonPath('data.2.cfdi_uuid', FAC21_UUID)
        ->assertJsonPath('data.2.file_name', 'path.xml')
        ->assertJsonPath('data.2.invoice.id', $invoice->id)
        ->assertJsonPath('data.2.issued_by.id', $user->id)
        ->assertJsonPath('data.2.plan.type', 'package')
        ->assertJsonPath('data.2.plan.name', 'Básico')
        ->assertJsonPath('data.1.status', 'failed');

    expect($response->getContent())->not->toContain('file_location', 'cfdi/secret/path.xml');
});

test('las rutas de saldo piden sesión', function (string $uri) {
    $this->getJson($uri)->assertUnauthorized();
})->with(['/api/billing/stamps', '/api/billing/bills']);
