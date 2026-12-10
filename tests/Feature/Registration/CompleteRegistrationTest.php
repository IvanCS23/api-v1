<?php

use App\Enums\CompanyPacSetupStatus;
use App\Enums\UserRole;
use App\Jobs\Registration\ProvisionCompanyOrganization;
use App\Models\Company;
use App\Models\FacturapiOrganization;
use App\Models\User;
use App\Notifications\VerifyEmailNotification;
use App\Services\Registration\EmailVerificationService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;

use function Pest\Laravel\actingAs;

/*
 * Registro de clientes — /registro/completar: el client captura razón
 * social, RFC, régimen y C.P. de SU empresa. Mismas validaciones del SAT
 * que PUT /api/company/fiscal, sin llamar a Facturapi; una sola vez. Con el
 * correo verificado se encola el alta de la organización.
 */

beforeEach(function () {
    Http::preventStrayRequests();
    Queue::fake();
});

/** @return array{Company, User} empresa recién registrada (sin datos fiscales) y su client */
function completeRegistrationSetup(bool $verified = true): array
{
    $company = Company::factory()->create([
        'trade_name' => 'Taller Ana',
        'legal_name' => null, 'rfc' => null, 'fiscal_regime' => null, 'postal_code' => null,
        'pac_setup_status' => CompanyPacSetupStatus::Pending,
    ]);
    $factory = User::factory()->client();

    return [$company, ($verified ? $factory : $factory->unverified())->create(['company_id' => $company->id])];
}

function completeRegistrationPayload(array $overrides = []): array
{
    return array_merge([
        'legal_name' => 'ANA LOPEZ RUIZ',
        'rfc' => 'lora800101ab1',
        'fiscal_regime' => '612',
        'postal_code' => '06010',
    ], $overrides);
}

test('guarda los datos fiscales sin Facturapi y encola el alta si el correo está verificado', function () {
    [$company, $client] = completeRegistrationSetup();

    actingAs($client, 'api')->postJson('/api/registration/fiscal-data', completeRegistrationPayload())
        ->assertOk()
        ->assertJsonPath('company.fiscal_data_complete', true)
        ->assertJsonPath('company.pac_setup.status', 'pending');

    $company->refresh();
    expect($company->rfc)->toBe('LORA800101AB1')
        ->and($company->legal_name)->toBe('ANA LOPEZ RUIZ')
        ->and($company->fiscal_regime)->toBe('612')
        ->and($company->postal_code)->toBe('06010')
        ->and($company->trade_name)->toBe('Taller Ana')
        ->and(DB::table('facturapi_organizations')->where('company_id', $company->id)->exists())->toBeFalse();

    Queue::assertPushed(ProvisionCompanyOrganization::class, fn (ProvisionCompanyOrganization $job): bool => $job->companyId === $company->id);
    Http::assertNothingSent();
});

test('sin correo verificado guarda pero no encola; al verificar se encola', function () {
    Notification::fake();
    [$company, $client] = completeRegistrationSetup(verified: false);

    actingAs($client, 'api')->postJson('/api/registration/fiscal-data', completeRegistrationPayload())->assertOk();

    expect($company->fresh()->hasFiscalIdentity())->toBeTrue();
    Queue::assertNotPushed(ProvisionCompanyOrganization::class);

    app(EmailVerificationService::class)->send($client);
    $token = null;
    Notification::assertSentTo($client, VerifyEmailNotification::class, function ($n) use (&$token): bool {
        $token = $n->token;

        return true;
    });

    $this->postJson('/api/email/verify', ['token' => $token])->assertOk();
    Queue::assertPushed(ProvisionCompanyOrganization::class, fn (ProvisionCompanyOrganization $job): bool => $job->companyId === $company->id);
});

test('verificar el correo sin datos fiscales no encola nada', function () {
    Notification::fake();
    [, $client] = completeRegistrationSetup(verified: false);

    app(EmailVerificationService::class)->send($client);
    $token = null;
    Notification::assertSentTo($client, VerifyEmailNotification::class, function ($n) use (&$token): bool {
        $token = $n->token;

        return true;
    });

    $this->postJson('/api/email/verify', ['token' => $token])->assertOk();
    Queue::assertNotPushed(ProvisionCompanyOrganization::class);
});

test('validaciones del SAT: 422 con los problemas por campo y no se guarda nada', function (array $override, string $code) {
    [$company, $client] = completeRegistrationSetup();

    $response = actingAs($client, 'api')->postJson('/api/registration/fiscal-data', completeRegistrationPayload($override))
        ->assertUnprocessable()
        ->assertJsonPath('code', 'COMPANY_FISCAL_DATA_INVALID');

    expect(collect($response->json('issues'))->pluck('code'))->toContain($code)
        ->and($company->fresh()->rfc)->toBeNull();
    Queue::assertNotPushed(ProvisionCompanyOrganization::class);
})->with([
    'RFC inválido' => [['rfc' => 'ABC'], 'COMPANY_RFC_INVALID'],
    'RFC genérico' => [['rfc' => 'XAXX010101000'], 'COMPANY_RFC_GENERIC'],
    'régimen de persona moral con RFC de física' => [['fiscal_regime' => '601'], 'COMPANY_FISCAL_REGIME_INVALID'],
    'sin razón social' => [['legal_name' => ''], 'COMPANY_LEGAL_NAME_MISSING'],
    'C.P. inválido' => [['postal_code' => '6010'], 'COMPANY_POSTAL_CODE_INVALID'],
]);

test('RFC ya usado por otra empresa: 409 COMPANY_RFC_TAKEN sin revelar cuál', function () {
    $other = Company::factory()->create(['rfc' => 'LORA800101AB1', 'legal_name' => 'OTRA EMPRESA']);
    [$company, $client] = completeRegistrationSetup();

    $response = actingAs($client, 'api')->postJson('/api/registration/fiscal-data', completeRegistrationPayload())
        ->assertStatus(409)
        ->assertJsonPath('code', 'COMPANY_RFC_TAKEN')
        ->assertJsonPath('message', 'Ese RFC ya está registrado; contacta a soporte');

    expect($response->getContent())->not->toContain('OTRA EMPRESA')
        ->and(array_keys($response->json()))->toBe(['code', 'message'])
        ->and($company->fresh()->rfc)->toBeNull();
});

test('sólo una vez: con datos fiscales ya capturados responde 409', function () {
    [$company, $client] = completeRegistrationSetup();
    actingAs($client, 'api')->postJson('/api/registration/fiscal-data', completeRegistrationPayload())->assertOk();

    actingAs($client, 'api')->postJson('/api/registration/fiscal-data', completeRegistrationPayload(['legal_name' => 'CAMBIO']))
        ->assertStatus(409)
        ->assertJsonPath('code', 'COMPANY_FISCAL_DATA_ALREADY_SET');

    expect($company->fresh()->legal_name)->toBe('ANA LOPEZ RUIZ');
    Queue::assertPushed(ProvisionCompanyOrganization::class, 1);
});

test('sólo el rol client completa el registro', function (UserRole $role) {
    [$company] = completeRegistrationSetup();
    $user = User::factory()->create(['company_id' => $company->id, 'role' => $role]);

    actingAs($user, 'api')->postJson('/api/registration/fiscal-data', completeRegistrationPayload())->assertForbidden();
    expect($company->fresh()->rfc)->toBeNull();
})->with([UserRole::Admin, UserRole::Accountant, UserRole::Sales, UserRole::Employee]);

test('PUT /api/company/fiscal también rechaza un RFC de otra empresa antes de llamar a Facturapi', function () {
    Company::factory()->create(['rfc' => 'LORA800101AB1']);
    $company = Company::factory()->create(['rfc' => 'AAA010101AAA']);
    FacturapiOrganization::factory()->create(['company_id' => $company->id]);
    $admin = User::factory()->create(['company_id' => $company->id, 'role' => UserRole::Admin]);

    actingAs($admin, 'api')->putJson('/api/company/fiscal', completeRegistrationPayload(['trade_name' => 'X']))
        ->assertStatus(409)
        ->assertJsonPath('code', 'COMPANY_RFC_TAKEN');

    Http::assertNothingSent();
    expect($company->fresh()->rfc)->toBe('AAA010101AAA');
});
