<?php

use App\Enums\CompanyPacSetupStatus;
use App\Enums\UserRole;
use App\Models\ClientPackage;
use App\Models\Company;
use App\Models\FacturapiOrganization;
use App\Models\Order;
use App\Models\User;
use App\Services\Bills\BillService;
use App\Services\Registration\TrialPackageService;
use App\Services\Subscriptions\BillingCalendar;
use App\Support\Billing\PacEnvironment;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\postJson;

/*
 * "Activar prueba": POST /api/billing/trial/activate y el estado que informa
 * GET /api/billing/stamps. El registro ya no otorga la prueba; la pide el
 * client cuando su empresa puede usarla.
 */

beforeEach(function () {
    Http::preventStrayRequests();
    config(['billing.trial_days' => 30]);
});

/**
 * Client de una empresa con todos los requisitos, salvo lo que se cambie.
 * $organization = null: sin organización de Facturapi vinculada.
 */
function trialReadyClient(array $company = [], array $user = [], ?array $organization = []): User
{
    $model = Company::factory()->create();
    $model->forceFill(array_merge(['pac_setup_status' => CompanyPacSetupStatus::Ready], $company))->save();
    if ($organization !== null) {
        FacturapiOrganization::factory()->testKey()->create(['company_id' => $model->id])->forceFill($organization)->save();
    }

    return User::factory()->client()->create(array_merge(['company_id' => $model->id, 'email_verified_at' => now()], $user));
}

function trialActivate(User $user)
{
    return actingAs($user, 'api')->postJson('/api/billing/trial/activate');
}

function trialState(User $user): array
{
    return actingAs($user, 'api')->getJson('/api/billing/stamps')->assertOk()->json('trial');
}

test('con todos los requisitos activa la prueba y responde el saldo nuevo', function () {
    $user = trialReadyClient();

    trialActivate($user)->assertCreated()
        ->assertJsonPath('stamp_balance.remaining', 3)
        ->assertJsonPath('trial.status', 'active')
        ->assertJsonPath('trial.active', true)
        ->assertJsonPath('trial.missing_requirements', []);

    $plan = ClientPackage::query()->where('company_id', $user->company_id)->sole();
    expect($plan->user_id)->toBe($user->id)->and($plan->stamps_total)->toBe(3);
    Http::assertNothingSent();
});

test('los días cuentan desde la activación, no desde el registro', function () {
    $user = trialReadyClient();
    $this->travel(20)->days();
    $today = app(BillingCalendar::class)->today();

    trialActivate($user)->assertCreated()->assertJsonPath('trial.expires_at', $today->addDays(29)->toDateString());

    expect(ClientPackage::query()->sole()->start_date->toDateString())->toBe($today->toDateString());
});

test('la segunda vez responde 409 y no crea otra prueba, aunque la pida otro client de la empresa', function () {
    $user = trialReadyClient();
    $other = User::factory()->client()->create(['company_id' => $user->company_id, 'email_verified_at' => now()]);
    trialActivate($user)->assertCreated();

    foreach ([$user, $other] as $again) {
        trialActivate($again)->assertConflict()->assertJsonPath('code', 'TRIAL_ALREADY_USED');
    }

    expect(ClientPackage::query()->count())->toBe(1)->and(Order::query()->count())->toBe(1);
});

test('una empresa que la recibió al registrarse la conserva: 409 aunque le falten requisitos', function () {
    $user = trialReadyClient(['pac_setup_status' => CompanyPacSetupStatus::Pending], ['email_verified_at' => null]);
    app(TrialPackageService::class)->grant($user->company, $user);

    trialActivate($user)->assertConflict()->assertJsonPath('code', 'TRIAL_ALREADY_USED');

    expect(trialState($user))->toMatchArray(['status' => 'active', 'remaining' => 3, 'missing_requirements' => []]);
});

test('si falta un requisito responde 422 con la lista y no activa nada', function (array $company, array $user, array $missing, ?array $organization = []) {
    $client = trialReadyClient($company, $user, $organization);

    trialActivate($client)->assertUnprocessable()
        ->assertJsonPath('code', 'TRIAL_REQUIREMENTS_MISSING')
        ->assertJsonPath('missing_requirements', $missing);

    expect(trialState($client))->toMatchArray(['status' => 'available', 'active' => false, 'missing_requirements' => $missing])
        ->and(Order::query()->count())->toBe(0)
        ->and(DB::table('company_trials')->count())->toBe(0);
})->with([
    'correo sin verificar' => [[], ['email_verified_at' => null], ['email_verified']],
    'sin datos fiscales' => [['rfc' => null], [], ['fiscal_data']],
    'alta pendiente' => [['pac_setup_status' => CompanyPacSetupStatus::Pending], [], ['pac_setup']],
    'alta en proceso' => [['pac_setup_status' => CompanyPacSetupStatus::Creating], [], ['pac_setup']],
    'alta fallida' => [['pac_setup_status' => CompanyPacSetupStatus::Failed], [], ['pac_setup']],
    'alta pendiente y sin organización: sólo se pide terminar el alta' => [['pac_setup_status' => CompanyPacSetupStatus::Pending], [], ['pac_setup'], null],
    'empresa del operador sin organización vinculada' => [['pac_setup_status' => null], [], ['pac_organization'], null],
    'organización vinculada sin llave Test' => [['pac_setup_status' => null], [], ['pac_organization'], ['test_secret_key' => null]],
    'alta terminada que perdió su organización' => [[], [], ['pac_organization'], null],
    'todo' => [['rfc' => null, 'pac_setup_status' => CompanyPacSetupStatus::Pending], ['email_verified_at' => null], ['email_verified', 'fiscal_data', 'pac_setup'], null],
]);

test('una empresa del operador con organización vinculada la activa aunque no tenga alta automática', function () {
    $user = trialReadyClient(['pac_setup_status' => null]);

    expect(trialState($user))->toMatchArray(['status' => 'available', 'missing_requirements' => []]);
    trialActivate($user)->assertCreated()->assertJsonPath('trial.status', 'active');
});

test('la organización de otra empresa no cuenta', function () {
    FacturapiOrganization::factory()->testKey()->create();

    trialActivate(trialReadyClient(['pac_setup_status' => null], [], null))
        ->assertUnprocessable()
        ->assertJsonPath('missing_requirements', ['pac_organization']);
});

test('una empresa en Live no puede activarla y no la gasta', function (array $company) {
    $user = trialReadyClient($company, [], ['pac_environment' => PacEnvironment::LIVE]);

    trialActivate($user)->assertConflict()->assertJsonPath('code', 'TRIAL_NOT_AVAILABLE_IN_LIVE');

    expect(trialState($user))->toMatchArray(['status' => 'unavailable', 'active' => false, 'missing_requirements' => []])
        ->and(Order::query()->count())->toBe(0)
        ->and(DB::table('company_trials')->count())->toBe(0);

    // Si el operador la regresa a Test, la conserva disponible.
    FacturapiOrganization::query()->withoutGlobalScopes()->where('company_id', $user->company_id)->update(['pac_environment' => PacEnvironment::TEST]);
    trialActivate($user)->assertCreated();
})->with([
    'del autorregistro' => [[]],
    'del operador' => [['pac_setup_status' => null]],
]);

test('sólo el rol client puede activarla', function (UserRole $role) {
    $client = trialReadyClient();
    $user = User::factory()->create(['company_id' => $client->company_id, 'role' => $role]);

    trialActivate($user)->assertForbidden();

    expect(DB::table('company_trials')->count())->toBe(0);
})->with([
    'Admin' => [UserRole::Admin],
    'Accountant' => [UserRole::Accountant],
    'Sales' => [UserRole::Sales],
    'Employee' => [UserRole::Employee],
]);

test('activar pide sesión', function () {
    postJson('/api/billing/trial/activate')->assertUnauthorized();
});

test('la prueba disponible informa cuántas facturas trae', function () {
    expect(trialState(trialReadyClient()))->toBe([
        'active' => false,
        'status' => 'available',
        'missing_requirements' => [],
        'total' => 3,
        'used' => 0,
        'remaining' => 3,
        'expires_at' => null,
    ]);
});

test('exhausted cuando se gastan las 3, también después de vencer', function () {
    $user = trialReadyClient();
    trialActivate($user)->assertCreated();
    foreach (range(1, 3) as $n) {
        app(BillService::class)->reserve($user->company_id, null, null, PacEnvironment::TEST);
    }

    expect(trialState($user))->toMatchArray(['status' => 'exhausted', 'active' => true, 'used' => 3, 'remaining' => 0]);

    $this->travel(31)->days();
    expect(trialState($user))->toMatchArray(['status' => 'exhausted', 'active' => false]);
});

test('el último día sigue activa y al siguiente está expired, en hora de México', function () {
    $user = trialReadyClient();
    trialActivate($user)->assertCreated();
    $lastDay = ClientPackage::query()->sole()->end_date->toDateString();

    $this->travelTo(CarbonImmutable::parse($lastDay.' 23:30', BillingCalendar::TIMEZONE));
    expect(trialState($user))->toMatchArray(['status' => 'active', 'active' => true]);

    $this->travelTo(CarbonImmutable::parse($lastDay.' 23:30', BillingCalendar::TIMEZONE)->addHour());
    expect(trialState($user))->toMatchArray(['status' => 'expired', 'active' => false, 'remaining' => 3]);

    trialActivate($user)->assertConflict();
});

test('used cuando la prueba ya no sirve por otra razón: la empresa pasó a Live', function () {
    $user = trialReadyClient();
    trialActivate($user)->assertCreated();
    FacturapiOrganization::query()->withoutGlobalScopes()->where('company_id', $user->company_id)->update(['pac_environment' => PacEnvironment::LIVE]);

    expect(trialState($user))->toMatchArray(['status' => 'used', 'active' => false]);
    trialActivate($user)->assertConflict()->assertJsonPath('code', 'TRIAL_ALREADY_USED');
});
