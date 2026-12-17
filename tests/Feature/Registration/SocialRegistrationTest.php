<?php

use App\Enums\CompanyPacSetupStatus;
use App\Enums\SocialProvider;
use App\Enums\UserRole;
use App\Models\ClientPackage;
use App\Models\Company;
use App\Models\SocialAccount;
use App\Models\User;
use App\Notifications\VerifyEmailNotification;
use App\Services\Auth\SocialLoginService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\GoogleProvider;
use Laravel\Socialite\Two\User as SocialiteTwoUser;

use function Pest\Laravel\get;
use function Pest\Laravel\postJson;

/*
 * Registro de clientes con Google/Microsoft: si el callback no encuentra
 * usuario, crea un ticket de registro (caché, un solo uso, 10 min) atado al
 * code_challenge PKCE. El canje responde signup_required y
 * POST /api/register/social crea la empresa, el client verificado y
 * el vínculo (la prueba la activa después el cliente).
 */
const SIGNUP_VERIFIER = 'dBjftJeZ4CVP-mB92K27uhbUJU1p1r_wW1gFWFOEjXk';
const SIGNUP_CHALLENGE = 'E9Melhoa2OwvFrEMTJguCHaoeK1t8URWbuGJSstw-cM';
const SIGNUP_OTHER_VERIFIER = 'otroVerifierDelAtacante-0123456789abcdefghijkl';
const SIGNUP_FRONTEND = 'http://127.0.0.1:3000';

beforeEach(function () {
    config([
        'app.frontend_url' => SIGNUP_FRONTEND,
        'services.google.client_id' => 'google-id',
        'services.google.client_secret' => 'google-secret',
        'services.google.redirect' => 'http://localhost:8000/api/auth/google/callback',
    ]);
    Notification::fake();
});

function signupFakeGoogle(string $email = 'nueva@example.com', string $id = 'g-new', string $name = 'Nueva Persona'): void
{
    $socialUser = (new SocialiteTwoUser)
        ->setRaw(['sub' => $id, 'email' => $email, 'email_verified' => true])
        ->map(['id' => $id, 'email' => $email, 'name' => $name]);

    $provider = Mockery::mock(GoogleProvider::class);
    $provider->shouldReceive('stateless')->andReturnSelf();
    $provider->shouldReceive('user')->andReturn($socialUser);

    Socialite::shouldReceive('driver')->with('google')->andReturn($provider);
}

/** Callback de Google; devuelve la redirección. */
function signupCallback()
{
    $state = app(SocialLoginService::class)->createState(SocialProvider::Google, SIGNUP_CHALLENGE);

    return get('/api/auth/google/callback?'.http_build_query(['state' => $state, 'code' => 'codigo-del-proveedor']));
}

function signupCodeFrom($response): string
{
    $location = (string) $response->assertRedirect()->headers->get('Location');
    expect($location)->toStartWith(SIGNUP_FRONTEND.'/auth/callback?');
    parse_str((string) parse_url($location, PHP_URL_QUERY), $query);
    expect(array_keys($query))->toBe(['code']);

    return $query['code'];
}

/** Callback + canje: devuelve el signup_token. */
function signupToken(string $email = 'nueva@example.com'): string
{
    signupFakeGoogle($email);
    $code = signupCodeFrom(signupCallback());

    return postJson('/api/auth/social/exchange', ['code' => $code, 'code_verifier' => SIGNUP_VERIFIER])
        ->assertOk()
        ->json('signup_token');
}

function signupPayload(string $token, array $overrides = []): array
{
    return array_merge([
        'signup_token' => $token,
        'code_verifier' => SIGNUP_VERIFIER,
        'first_name' => 'Nueva',
        'last_name' => 'Persona Díaz',
        'phone' => '5587654321',
        'accepted_terms' => true,
    ], $overrides);
}

test('callback sin usuario: código de registro (el correo no viaja en la URL) y el canje responde signup_required', function () {
    signupFakeGoogle();
    $response = signupCallback();

    expect((string) $response->headers->get('Location'))->not->toContain('nueva')
        ->and(User::query()->count())->toBe(0);

    postJson('/api/auth/social/exchange', ['code' => signupCodeFrom($response), 'code_verifier' => SIGNUP_VERIFIER])
        ->assertOk()
        ->assertJsonPath('status', 'signup_required')
        ->assertJsonPath('email', 'nueva@example.com')
        ->assertJsonPath('name', 'Nueva Persona')
        ->assertJsonMissingPath('token')
        ->assertJsonStructure(['status', 'signup_token', 'email', 'name']);
});

test('el canje del código de registro exige el verifier del navegador', function () {
    signupFakeGoogle();
    $code = signupCodeFrom(signupCallback());

    postJson('/api/auth/social/exchange', ['code' => $code, 'code_verifier' => SIGNUP_OTHER_VERIFIER])
        ->assertUnprocessable()
        ->assertJsonPath('code', 'INVALID_CODE');

    // El código se consumió con el intento fallido.
    postJson('/api/auth/social/exchange', ['code' => $code, 'code_verifier' => SIGNUP_VERIFIER])->assertUnprocessable();
});

test('POST /api/register/social crea empresa, client verificado y vínculo, sin prueba y con contraseña inutilizable', function () {
    $token = signupToken();

    $response = postJson('/api/register/social', signupPayload($token))
        ->assertCreated()
        ->assertJsonPath('user.role', 'client')
        ->assertJsonPath('user.email', 'nueva@example.com');

    $user = User::query()->where('email', 'nueva@example.com')->sole();
    $company = Company::query()->findOrFail($user->company_id);

    expect($user->role)->toBe(UserRole::Client)
        ->and($user->email_verified_at)->not->toBeNull()
        ->and($user->accepted_terms_at)->not->toBeNull()
        ->and($user->name)->toBe('Nueva Persona Díaz')
        ->and($user->phone)->toBe('5587654321')
        ->and($user->must_change_password)->toBeFalse()
        ->and($user->password)->not->toBeEmpty()
        ->and(Hash::check('', $user->password))->toBeFalse()
        ->and($company->trade_name)->toBe('Nueva Persona Díaz')
        ->and($company->email)->toBe('nueva@example.com')
        ->and($company->rfc)->toBeNull()
        ->and($company->pac_setup_status)->toBe(CompanyPacSetupStatus::Pending)
        ->and(SocialAccount::query()->where('user_id', $user->id)->where('provider', 'google')->value('provider_user_id'))->toBe('g-new')
        ->and(ClientPackage::query()->count())->toBe(0)
        ->and(DB::table('company_trials')->count())->toBe(0);

    // El correo ya lo verificó Google: no se manda enlace.
    Notification::assertNotSentTo($user, VerifyEmailNotification::class);

    $this->withToken($response->json('token'))->getJson('/api/user')->assertOk()->assertJsonPath('user.id', $user->id);

    // Con contraseña no entra: nadie la conoce.
    postJson('/api/login', ['email' => 'nueva@example.com', 'password' => 'password', 'portal' => 'app'])->assertUnprocessable();
});

test('después del registro, el login social entra normal por el vínculo', function () {
    postJson('/api/register/social', signupPayload(signupToken()))->assertCreated();

    signupFakeGoogle();
    $code = signupCodeFrom(signupCallback());

    postJson('/api/auth/social/exchange', ['code' => $code, 'code_verifier' => SIGNUP_VERIFIER])
        ->assertOk()
        ->assertJsonStructure(['token', 'user'])
        ->assertJsonPath('user.email', 'nueva@example.com');
});

test('ticket atado al verifier: con otro verifier se rechaza y queda consumido', function () {
    $token = signupToken();

    postJson('/api/register/social', signupPayload($token, ['code_verifier' => SIGNUP_OTHER_VERIFIER]))
        ->assertUnprocessable()
        ->assertJsonPath('code', 'SIGNUP_TOKEN_INVALID');

    postJson('/api/register/social', signupPayload($token))
        ->assertUnprocessable()
        ->assertJsonPath('code', 'SIGNUP_TOKEN_INVALID');

    expect(User::query()->count())->toBe(0);
});

test('ticket reusado: 422 y no crea una segunda cuenta', function () {
    $token = signupToken();

    postJson('/api/register/social', signupPayload($token))->assertCreated();
    postJson('/api/register/social', signupPayload($token))
        ->assertUnprocessable()
        ->assertJsonPath('code', 'SIGNUP_TOKEN_INVALID');

    expect(User::query()->count())->toBe(1)
        ->and(Company::query()->count())->toBe(1);
});

test('ticket vencido (10 minutos): 422', function () {
    $token = signupToken();
    $this->travel(11)->minutes();

    postJson('/api/register/social', signupPayload($token))
        ->assertUnprocessable()
        ->assertJsonPath('code', 'SIGNUP_TOKEN_INVALID');
});

test('datos incompletos: 422 de validación sin gastar el ticket', function () {
    $token = signupToken();

    postJson('/api/register/social', signupPayload($token, ['phone' => '', 'accepted_terms' => false]))
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['phone', 'accepted_terms']);

    postJson('/api/register/social', signupPayload($token))->assertCreated();
});

test('el correo se registró en el intervalo: 409 EMAIL_TAKEN sin crear nada', function () {
    $token = signupToken();
    User::factory()->create(['email' => 'nueva@example.com']);
    $companies = Company::query()->count();

    postJson('/api/register/social', signupPayload($token))
        ->assertStatus(409)
        ->assertJsonPath('code', 'EMAIL_TAKEN');

    expect(Company::query()->count())->toBe($companies)
        ->and(SocialAccount::query()->count())->toBe(0);
});

test('usuario existente con otro rol recibe el error genérico', function () {
    $company = Company::factory()->create();
    User::factory()->create(['company_id' => $company->id, 'email' => 'admin@example.com', 'role' => UserRole::Admin]);
    signupFakeGoogle('admin@example.com', 'g-admin');

    $location = (string) signupCallback()->headers->get('Location');
    parse_str((string) parse_url($location, PHP_URL_QUERY), $query);
    expect($query)->toBe(['error' => 'invalid_credentials'])
        ->and(Company::query()->count())->toBe(1);
});

test('un client existente entra normal: no hay registro', function () {
    $company = Company::factory()->create();
    User::factory()->client()->create(['company_id' => $company->id, 'email' => 'cliente@example.com']);
    signupFakeGoogle('cliente@example.com', 'g-client');
    $code = signupCodeFrom(signupCallback());

    postJson('/api/auth/social/exchange', ['code' => $code, 'code_verifier' => SIGNUP_VERIFIER])
        ->assertOk()
        ->assertJsonStructure(['token', 'user']);
});
