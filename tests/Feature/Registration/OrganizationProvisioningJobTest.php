<?php

use App\Enums\CompanyPacSetupStatus;
use App\Enums\FacturapiOrganizationAuditAction;
use App\Enums\UserRole;
use App\Exceptions\Billing\PacException;
use App\Jobs\Registration\ProvisionCompanyOrganization;
use App\Models\Company;
use App\Models\FacturapiOrganization;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\User;
use App\Services\Billing\InvoicePacReadinessService;
use App\Support\Registration\OrganizationName;
use App\Support\Registration\PacSetupState;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;

use function Pest\Laravel\actingAs;

/*
 * Registro de clientes — Alta automática de la organización de Facturapi
 * (job). Facturapi siempre falseado: ninguna llamada real.
 *
 * - Nombre único fijo (nombre comercial + fragmento del uuid) sólo para
 *   crearla; el nombre visible en PDF y correos sale de PUT /legal
 *   (legal.name = nombre comercial).
 * - Idempotente y reanudable; una organización por empresa como máximo.
 * - Tope diario global; auditoría con source = self_registration.
 */
const SELF_REG_USER_KEY = 'sk_user_SELF_REGISTRATION_USER_KEY_91';
const SELF_REG_TEST_KEY = 'sk_test_SELF_REGISTERED_ORG_KEY_4c2d';
const SELF_REG_ORG = 'selforg00000000000000aa1';

beforeEach(function () {
    config([
        'services.facturapi.base_url' => 'https://example-pac.test/v2',
        'services.facturapi.user_key' => SELF_REG_USER_KEY,
        'billing.pac_mode' => 'test',
        'billing.self_registration_daily_org_limit' => 20,
    ]);
    Http::preventStrayRequests();
});

function selfRegOrganization(string $id = SELF_REG_ORG, ?string $legalName = null): array
{
    return [
        'id' => $id,
        'legal' => ['name' => $legalName, 'legal_name' => $legalName === null ? null : 'ANA LOPEZ RUIZ', 'tax_id' => null, 'tax_system' => $legalName === null ? null : '612'],
        'certificate' => ['has_certificate' => false],
        'pending_steps' => [],
    ];
}

/**
 * Llamarla otra vez en la misma prueba cambia las respuestas (Http::fake
 * acumula callbacks y el primero gana, así que se instala una sola vez).
 *
 * @param  array<string, Closure>  $overrides  'search', 'create', 'apikey', 'me', 'legal'
 */
function selfRegFakeFacturapi(array $overrides = []): void
{
    $GLOBALS['selfRegResponses'] = array_merge([
        'search' => fn () => Http::response(['data' => []]),
        'create' => fn () => Http::response(selfRegOrganization()),
        'apikey' => fn () => Http::response(json_encode(SELF_REG_TEST_KEY), 200, ['Content-Type' => 'application/json']),
        'me' => fn () => Http::response(selfRegOrganization()),
        'legal' => fn () => Http::response(selfRegOrganization(legalName: 'Taller Ana')),
    ], $overrides);

    if (($GLOBALS['selfRegFakeApp'] ?? null) === app()) {
        return;
    }

    $GLOBALS['selfRegFakeApp'] = app();

    Http::fake(function (Request $request) {
        $responses = $GLOBALS['selfRegResponses'];
        $path = parse_url($request->url(), PHP_URL_PATH);

        return match (true) {
            $request->method() === 'GET' && $path === '/v2/organizations' => $responses['search'](),
            $request->method() === 'POST' && $path === '/v2/organizations' => $responses['create'](),
            $request->method() === 'GET' && str_ends_with($path, '/apikeys/test') => $responses['apikey'](),
            $request->method() === 'GET' && $path === '/v2/organizations/me' => $responses['me'](),
            $request->method() === 'PUT' && str_ends_with($path, '/legal') => $responses['legal'](),
            default => throw new RuntimeException("Petición inesperada: {$request->method()} {$path}"),
        };
    });
}

/** @return array{Company, User} */
function selfRegCompany(array $company = [], bool $verified = true): array
{
    $company = Company::factory()->create(array_merge([
        'trade_name' => 'Taller Ana',
        'legal_name' => 'ANA LOPEZ RUIZ',
        'rfc' => 'LORA800101AB1',
        'fiscal_regime' => '612',
        'postal_code' => '06010',
        'email' => 'ana@example.com',
        'pac_setup_status' => CompanyPacSetupStatus::Pending,
    ], $company));
    $factory = User::factory()->client();

    return [$company, ($verified ? $factory : $factory->unverified())->create(['company_id' => $company->id])];
}

function selfRegRun(Company $company): void
{
    app()->call([new ProvisionCompanyOrganization($company->id), 'handle']);
}

function selfRegRequests(string $method, string $suffix = ''): int
{
    return Http::recorded(fn (Request $r): bool => $r->method() === $method && str_ends_with(parse_url($r->url(), PHP_URL_PATH), $suffix))->count();
}

test('crea la organización con nombre único, guarda la llave Test, aplica PUT /legal con el nombre comercial y queda ready', function () {
    selfRegFakeFacturapi();
    [$company] = selfRegCompany();
    $uniqueName = OrganizationName::for($company);

    selfRegRun($company);

    $company->refresh();
    $organization = DB::table('facturapi_organizations')->where('company_id', $company->id)->sole();

    expect($uniqueName)->toStartWith('Taller Ana ')
        ->and($uniqueName)->toContain(substr(str_replace('-', '', $company->uuid), 0, 8))
        ->and($company->pac_setup_status)->toBe(CompanyPacSetupStatus::Ready)
        ->and($company->pac_setup_error)->toBeNull()
        ->and($organization->organization_id)->toBe(SELF_REG_ORG)
        ->and(decrypt($organization->test_secret_key, false))->toBe(SELF_REG_TEST_KEY);

    Http::assertSent(fn (Request $r): bool => $r->method() === 'POST' && $r['name'] === $uniqueName);

    // El nombre visible (legal.name) es el nombre comercial, sin el fragmento del uuid.
    Http::assertSent(function (Request $r) use ($uniqueName): bool {
        if ($r->method() !== 'PUT') {
            return false;
        }

        return $r['name'] === 'Taller Ana'
            && ! str_contains(json_encode($r->data()), substr($uniqueName, -8))
            && $r['legal_name'] === 'ANA LOPEZ RUIZ'
            && $r['tax_system'] === '612'
            && $r['support_email'] === 'ana@example.com'
            && $r['address']['zip'] === '06010';
    });

    $audits = DB::table('facturapi_organization_audits')->where('company_id', $company->id)->orderBy('id')->get();
    expect($audits->pluck('action')->all())->toBe(['organization_created', 'test_key_stored', 'legal_updated'])
        ->and($audits->pluck('source')->unique()->values()->all())->toBe(['self_registration'])
        ->and(json_encode($audits->pluck('metadata')))->not->toContain(SELF_REG_TEST_KEY)
        ->and(json_encode($audits->pluck('metadata')))->not->toContain(SELF_REG_USER_KEY);
});

test('idempotente: ya lista, no vuelve a llamar a Facturapi', function () {
    selfRegFakeFacturapi();
    [$company] = selfRegCompany();
    selfRegRun($company);
    $calls = Http::recorded()->count();

    selfRegRun($company->fresh());

    expect(Http::recorded()->count())->toBe($calls)
        ->and(DB::table('facturapi_organizations')->where('company_id', $company->id)->count())->toBe(1);
});

test('reanuda: con la organización guardada sin llave no hace otro POST', function () {
    selfRegFakeFacturapi(['apikey' => fn () => Http::response(['message' => 'error'], 500)]);
    [$company] = selfRegCompany();

    expect(fn () => selfRegRun($company))->toThrow(PacException::class);
    expect($company->fresh()->pac_setup_status)->toBe(CompanyPacSetupStatus::Creating)
        ->and(DB::table('facturapi_organizations')->where('company_id', $company->id)->sole()->test_secret_key)->toBeNull();

    selfRegFakeFacturapi(['create' => fn () => throw new RuntimeException('No debe crear otra')]);
    $posts = selfRegRequests('POST');
    selfRegRun($company->fresh());

    expect($company->fresh()->pac_setup_status)->toBe(CompanyPacSetupStatus::Ready)
        ->and(selfRegRequests('POST'))->toBe($posts)
        ->and(DB::table('facturapi_organizations')->where('company_id', $company->id)->count())->toBe(1);
});

test('respuesta ambigua al crear: reintenta, la encuentra por nombre y la vincula sin un segundo POST', function () {
    selfRegFakeFacturapi(['create' => fn () => throw new ConnectionException('timeout')]);
    [$company] = selfRegCompany();

    expect(fn () => selfRegRun($company))->toThrow(ConnectionException::class);
    expect(DB::table('facturapi_organizations')->where('company_id', $company->id)->exists())->toBeFalse()
        ->and($company->fresh()->pac_setup_status)->toBe(CompanyPacSetupStatus::Creating);

    selfRegFakeFacturapi([
        'search' => fn () => Http::response(['data' => [selfRegOrganization()]]),
        'create' => fn () => throw new RuntimeException('No debe crear otra'),
    ]);
    $posts = selfRegRequests('POST');
    selfRegRun($company->fresh());

    expect(DB::table('facturapi_organizations')->where('company_id', $company->id)->sole()->organization_id)->toBe(SELF_REG_ORG)
        ->and($company->fresh()->pac_setup_status)->toBe(CompanyPacSetupStatus::Ready)
        ->and(selfRegRequests('POST'))->toBe($posts);
});

test('más de una organización con el nombre único: failed sin crear otra', function () {
    selfRegFakeFacturapi(['search' => fn () => Http::response(['data' => [selfRegOrganization('a1'), selfRegOrganization('b2')]])]);
    [$company] = selfRegCompany();

    selfRegRun($company);

    expect($company->fresh()->pac_setup_status)->toBe(CompanyPacSetupStatus::Failed)
        ->and($company->fresh()->pac_setup_error)->toBe(PacSetupState::NAME_CONFLICT)
        ->and(selfRegRequests('POST'))->toBe(0);
});

test('una organización por empresa: si ya tiene una (del operador) no crea otra', function () {
    selfRegFakeFacturapi();
    [$company] = selfRegCompany();
    FacturapiOrganization::factory()->testKey()->create(['company_id' => $company->id, 'organization_id' => SELF_REG_ORG]);

    selfRegRun($company);

    expect(selfRegRequests('POST'))->toBe(0)
        ->and(selfRegRequests('GET', '/apikeys/test'))->toBe(0)
        ->and(selfRegRequests('PUT', '/legal'))->toBe(1)
        ->and(DB::table('facturapi_organizations')->where('company_id', $company->id)->count())->toBe(1)
        ->and($company->fresh()->pac_setup_status)->toBe(CompanyPacSetupStatus::Ready);
});

test('tope diario global: espera al día siguiente sin llamar a Facturapi y lo registra', function () {
    Queue::fake();
    Log::spy();
    config(['billing.self_registration_daily_org_limit' => 1]);
    selfRegFakeFacturapi();
    [$other] = selfRegCompany(['rfc' => 'BBBB800101AB1', 'email' => 'otra@example.com']);
    DB::table('facturapi_organization_audits')->insert([
        'company_id' => $other->id, 'organization_id' => 'x', 'source' => 'self_registration',
        'action' => FacturapiOrganizationAuditAction::OrganizationCreated->value, 'created_at' => now(),
    ]);
    [$company] = selfRegCompany();

    selfRegRun($company);

    expect(Http::recorded()->count())->toBe(0)
        ->and($company->fresh()->pac_setup_status)->toBe(CompanyPacSetupStatus::Pending);
    Queue::assertPushed(ProvisionCompanyOrganization::class, fn (ProvisionCompanyOrganization $job): bool => $job->companyId === $company->id && $job->delay !== null);
    Log::shouldHaveReceived('warning')->withArgs(fn (string $message, array $context = []): bool => $message === 'self_registration.daily_org_limit_reached' && $context['company_id'] === $company->id)->once();
});

test('las organizaciones del operador (source console) no cuentan para el tope', function () {
    config(['billing.self_registration_daily_org_limit' => 1]);
    selfRegFakeFacturapi();
    [$other] = selfRegCompany(['rfc' => 'BBBB800101AB1', 'email' => 'otra@example.com']);
    DB::table('facturapi_organization_audits')->insert([
        'company_id' => $other->id, 'organization_id' => 'x', 'source' => 'console',
        'action' => FacturapiOrganizationAuditAction::OrganizationCreated->value, 'created_at' => now(),
    ]);
    [$company] = selfRegCompany();

    selfRegRun($company);

    expect($company->fresh()->pac_setup_status)->toBe(CompanyPacSetupStatus::Ready);
});

test('Facturapi rechaza los datos: failed con código seguro, sin el error crudo', function () {
    selfRegFakeFacturapi(['legal' => fn () => Http::response(['message' => 'legal_name inválido: secreto-del-pac'], 400)]);
    [$company, $client] = selfRegCompany();

    selfRegRun($company);

    $company->refresh();
    expect($company->pac_setup_status)->toBe(CompanyPacSetupStatus::Failed)
        ->and($company->pac_setup_error)->toBe(PacSetupState::REJECTED_DATA);

    $json = actingAs($client, 'api')->getJson('/api/user')->assertOk()
        ->assertJsonPath('user.company.pac_setup.status', 'failed')
        ->assertJsonPath('user.company.pac_setup.error_code', PacSetupState::REJECTED_DATA)
        ->assertJsonPath('user.company.pac_setup.can_retry', true)
        ->getContent();

    expect($json)->not->toContain('secreto-del-pac');
});

test('al agotar los reintentos (failed) queda facturapi_unavailable', function () {
    [$company] = selfRegCompany(['pac_setup_status' => CompanyPacSetupStatus::Creating]);

    (new ProvisionCompanyOrganization($company->id))->failed(new ConnectionException('timeout'));

    expect($company->fresh()->pac_setup_status)->toBe(CompanyPacSetupStatus::Failed)
        ->and($company->fresh()->pac_setup_error)->toBe(PacSetupState::UNAVAILABLE);
});

test('no corre sin correo verificado ni sin datos fiscales', function (array $company, bool $verified) {
    selfRegFakeFacturapi();
    [$model] = selfRegCompany($company, $verified);

    selfRegRun($model);

    expect(Http::recorded()->count())->toBe(0)
        ->and($model->fresh()->pac_setup_status)->toBe(CompanyPacSetupStatus::Pending);
})->with([
    'sin verificar' => [[], false],
    'sin RFC' => [['rfc' => null], true],
]);

test('el job reintenta con backoff', function () {
    $job = new ProvisionCompanyOrganization(1);

    expect($job->tries)->toBeGreaterThanOrEqual(3)
        ->and($job->backoff())->toBe([60, 300, 900, 3600]);
});

// ---------------- Emisión bloqueada hasta ready ----------------

test('mientras el alta no esté ready, la emisión se bloquea (el nombre con uuid nunca llega a un CFDI)', function (CompanyPacSetupStatus $status, bool $blocked) {
    [$company, $client] = selfRegCompany(['pac_setup_status' => $status]);
    $invoice = Invoice::factory()->create(['company_id' => $company->id, 'payment_form' => '03', 'payment_method' => 'PUE']);
    InvoiceItem::factory()->create(['invoice_id' => $invoice->id]);

    $codes = collect(app(InvoicePacReadinessService::class)->evaluate($invoice->fresh(['items']))['errors'])->pluck('code');

    expect($codes->contains('COMPANY_PAC_SETUP_NOT_READY'))->toBe($blocked);
})->with([
    'pending' => [CompanyPacSetupStatus::Pending, true],
    'creating' => [CompanyPacSetupStatus::Creating, true],
    'failed' => [CompanyPacSetupStatus::Failed, true],
    'ready' => [CompanyPacSetupStatus::Ready, false],
]);

// ---------------- Reintento ----------------

test('reintentar: sólo el client de la empresa, sólo si falló; vuelve a pending y encola', function () {
    Queue::fake();
    [$company, $client] = selfRegCompany(['pac_setup_status' => CompanyPacSetupStatus::Failed, 'pac_setup_error' => PacSetupState::UNAVAILABLE]);

    actingAs($client, 'api')->postJson('/api/registration/pac-setup/retry')
        ->assertStatus(202)
        ->assertJsonPath('pac_setup.status', 'pending');

    expect($company->fresh()->pac_setup_status)->toBe(CompanyPacSetupStatus::Pending)
        ->and($company->fresh()->pac_setup_error)->toBeNull();
    Queue::assertPushed(ProvisionCompanyOrganization::class, fn (ProvisionCompanyOrganization $job): bool => $job->companyId === $company->id);
});

test('reintentar sin fallo previo: 409', function (CompanyPacSetupStatus $status) {
    Queue::fake();
    [, $client] = selfRegCompany(['pac_setup_status' => $status]);

    actingAs($client, 'api')->postJson('/api/registration/pac-setup/retry')
        ->assertStatus(409)
        ->assertJsonPath('code', 'COMPANY_PAC_SETUP_NOT_FAILED');
    Queue::assertNothingPushed();
})->with([CompanyPacSetupStatus::Pending, CompanyPacSetupStatus::Creating, CompanyPacSetupStatus::Ready]);

test('reintentar: otro rol de la empresa recibe 403 y un client de otra empresa no toca ésta', function () {
    Queue::fake();
    [$company] = selfRegCompany(['pac_setup_status' => CompanyPacSetupStatus::Failed, 'pac_setup_error' => PacSetupState::UNAVAILABLE]);
    $admin = User::factory()->create(['company_id' => $company->id, 'role' => UserRole::Admin]);
    [, $foreignClient] = selfRegCompany(['rfc' => 'BBBB800101AB1', 'email' => 'otra@example.com', 'pac_setup_status' => CompanyPacSetupStatus::Ready]);

    actingAs($admin, 'api')->postJson('/api/registration/pac-setup/retry')->assertForbidden();
    actingAs($foreignClient, 'api')->postJson('/api/registration/pac-setup/retry')->assertStatus(409);

    expect($company->fresh()->pac_setup_status)->toBe(CompanyPacSetupStatus::Failed);
    Queue::assertNothingPushed();
});

test('reintentar tiene límite: 3 por hora por empresa', function () {
    Queue::fake();
    [$company, $client] = selfRegCompany(['pac_setup_status' => CompanyPacSetupStatus::Failed, 'pac_setup_error' => PacSetupState::UNAVAILABLE]);

    foreach (range(1, 3) as $i) {
        $company->refresh()->forceFill(['pac_setup_status' => CompanyPacSetupStatus::Failed])->save();
        actingAs($client, 'api')->postJson('/api/registration/pac-setup/retry')->assertStatus(202);
    }

    $company->refresh()->forceFill(['pac_setup_status' => CompanyPacSetupStatus::Failed])->save();
    actingAs($client, 'api')->postJson('/api/registration/pac-setup/retry')->assertStatus(429);
});

test('el nombre de un conflicto no se puede reintentar (soporte)', function () {
    Queue::fake();
    [, $client] = selfRegCompany(['pac_setup_status' => CompanyPacSetupStatus::Failed, 'pac_setup_error' => PacSetupState::NAME_CONFLICT]);

    actingAs($client, 'api')->postJson('/api/registration/pac-setup/retry')
        ->assertStatus(409)
        ->assertJsonPath('code', 'COMPANY_PAC_SETUP_NEEDS_SUPPORT');
    Queue::assertNothingPushed();
});
