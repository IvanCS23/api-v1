<?php

use App\Enums\SocialProvider;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Models\AuditLog;
use App\Models\Company;
use App\Models\SocialAccount;
use App\Models\User;
use App\Notifications\ResetPasswordNotification;
use App\Services\Auth\SocialLoginService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\GoogleProvider;
use Laravel\Socialite\Two\User as SocialiteTwoUser;
use SocialiteProviders\Microsoft\MicrosoftUser;
use SocialiteProviders\Microsoft\Provider as MicrosoftProvider;

use function Pest\Laravel\get;
use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;
use function Pest\Laravel\withHeader;

/*
 * Login social (FAC-9) de punta a punta, con Socialite simulado (sin red). El
 * redirect sí usa el driver real: solo arma la URL del proveedor.
 *
 * El canje está atado al navegador con PKCE simple: Next.js manda el
 * challenge en el redirect y el verifier en el canje. Vector del RFC 7636
 * (apéndice B).
 */

const SOCIAL_VERIFIER = 'dBjftJeZ4CVP-mB92K27uhbUJU1p1r_wW1gFWFOEjXk';
const SOCIAL_CHALLENGE = 'E9Melhoa2OwvFrEMTJguCHaoeK1t8URWbuGJSstw-cM';
const SOCIAL_FRONTEND = 'http://127.0.0.1:3000';
const SOCIAL_MS_CONSUMER_TENANT = '9188040d-6c67-4c5b-b112-36a304b66dad';

function socialHttpConfigure(): void
{
    config([
        'app.frontend_url' => SOCIAL_FRONTEND,
        'services.google.client_id' => 'google-id',
        'services.google.client_secret' => 'google-secret',
        'services.google.redirect' => 'http://localhost:8000/api/auth/google/callback',
        'services.microsoft.client_id' => 'microsoft-id',
        'services.microsoft.client_secret' => 'microsoft-secret',
        'services.microsoft.redirect' => 'http://localhost:8000/api/auth/microsoft/callback',
        'services.microsoft.tenant' => 'common',
    ]);
}

function socialHttpClient(array $attributes = []): User
{
    return User::factory()->client()->create(array_merge([
        'company_id' => Company::factory()->create()->id,
        'email' => 'cliente@example.com',
        'password' => 'Clave-Cliente-2026',
    ], $attributes));
}

/** Simula que Google devolvió a este usuario en el callback. */
function socialHttpFakeGoogle(string $email = 'cliente@example.com', bool $verified = true, string $id = 'g-1'): void
{
    $socialUser = (new SocialiteTwoUser)
        ->setRaw(['sub' => $id, 'email' => $email, 'email_verified' => $verified])
        ->map(['id' => $id, 'email' => $email, 'name' => 'Cliente Google']);

    $provider = Mockery::mock(GoogleProvider::class);
    $provider->shouldReceive('stateless')->andReturnSelf();
    $provider->shouldReceive('user')->andReturn($socialUser);

    Socialite::shouldReceive('driver')->with('google')->andReturn($provider);
}

/** Simula que Microsoft devolvió este id_token (el correo de Graph es otro a propósito). */
function socialHttpFakeMicrosoft(array $claims): void
{
    $encode = fn (array $part): string => rtrim(strtr(base64_encode(json_encode($part)), '+/', '-_'), '=');

    $socialUser = (new MicrosoftUser)
        ->setRaw(['id' => 'ms-1', 'mail' => 'graph@otro-dominio.com'])
        ->map(['id' => 'ms-1', 'email' => 'graph@otro-dominio.com', 'name' => 'Cliente Microsoft']);
    $socialUser->setAccessTokenResponseBody([
        'access_token' => 'token-de-acceso',
        'id_token' => $encode(['alg' => 'RS256', 'typ' => 'JWT']).'.'.$encode($claims).'.firma',
    ]);

    $provider = Mockery::mock(MicrosoftProvider::class);
    $provider->shouldReceive('stateless')->andReturnSelf();
    $provider->shouldReceive('scopes')->andReturnSelf();
    $provider->shouldReceive('user')->andReturn($socialUser);

    Socialite::shouldReceive('driver')->with('microsoft')->andReturn($provider);
}

function socialHttpState(string $provider = 'google', string $challenge = SOCIAL_CHALLENGE): string
{
    return app(SocialLoginService::class)->createState(SocialProvider::from($provider), $challenge);
}

function socialHttpCallback(?string $state = null, array $query = [], string $provider = 'google')
{
    $state ??= socialHttpState($provider);

    return get("/api/auth/{$provider}/callback?".http_build_query(['state' => $state, 'code' => 'codigo-del-proveedor', ...$query]));
}

/**
 * Query de la redirección al frontend; exige que vaya a FRONTEND_URL/auth/callback.
 *
 * @return array<string, string>
 */
function socialHttpFrontendQuery($response): array
{
    $location = (string) $response->assertRedirect()->headers->get('Location');

    expect($location)->toStartWith(SOCIAL_FRONTEND.'/auth/callback?');
    parse_str((string) parse_url($location, PHP_URL_QUERY), $query);

    return $query;
}

function socialHttpCode($response): string
{
    $query = socialHttpFrontendQuery($response);
    expect(array_keys($query))->toBe(['code']);

    return $query['code'];
}

function socialHttpError($response): string
{
    $query = socialHttpFrontendQuery($response);
    expect(array_keys($query))->toBe(['error']);

    return $query['error'];
}

function socialHttpExchange(string $code, string $verifier = SOCIAL_VERIFIER)
{
    return postJson('/api/auth/social/exchange', ['code' => $code, 'code_verifier' => $verifier]);
}

/** Callback exitoso y canje: devuelve la respuesta del canje. */
function socialHttpLogin()
{
    socialHttpFakeGoogle();

    return socialHttpExchange(socialHttpCode(socialHttpCallback()));
}

// --- redirect -------------------------------------------------------------

test('el redirect exige un code_challenge válido', function (array $query) {
    socialHttpConfigure();
    Socialite::shouldReceive('driver')->never();

    getJson('/api/auth/google/redirect?'.http_build_query($query))
        ->assertUnprocessable()
        ->assertExactJson([
            'message' => 'La solicitud de inicio de sesión no es válida. Inténtalo de nuevo.',
            'code' => 'INVALID_CODE_CHALLENGE',
        ]);
})->with([
    'sin challenge' => [[]],
    'vacío' => [['code_challenge' => '']],
    '42 caracteres' => [['code_challenge' => substr(SOCIAL_CHALLENGE, 0, 42)]],
    '44 caracteres' => [['code_challenge' => SOCIAL_CHALLENGE.'A']],
    'con relleno =' => [['code_challenge' => substr(SOCIAL_CHALLENGE, 0, 42).'=']],
    'base64 normal (+ y /)' => [['code_challenge' => str_replace(['-', '_'], ['+', '/'], SOCIAL_CHALLENGE)]],
    'arreglo' => [['code_challenge' => [SOCIAL_CHALLENGE]]],
]);

test('sin credenciales del proveedor el redirect vuelve al frontend con provider_error', function (string $provider) {
    socialHttpConfigure();
    config(["services.{$provider}.client_id" => null]);

    $response = get("/api/auth/{$provider}/redirect?code_challenge=".SOCIAL_CHALLENGE);

    expect(socialHttpError($response))->toBe('provider_error');
})->with(['google', 'microsoft']);

test('un proveedor fuera de la lista da 404', function () {
    socialHttpConfigure();

    getJson('/api/auth/facebook/redirect?code_challenge='.SOCIAL_CHALLENGE)->assertNotFound();
    getJson('/api/auth/facebook/callback')->assertNotFound();
});

test('el redirect de Google guarda el challenge junto con el state', function () {
    socialHttpConfigure();

    $location = get('/api/auth/google/redirect?code_challenge='.SOCIAL_CHALLENGE)->assertRedirect()->headers->get('Location');
    parse_str((string) parse_url($location, PHP_URL_QUERY), $query);

    expect($location)->toStartWith('https://accounts.google.com/')
        ->and($query['redirect_uri'])->toBe('http://localhost:8000/api/auth/google/callback')
        // El challenge no viaja al proveedor: se queda en la caché con el state.
        ->and($location)->not->toContain(SOCIAL_CHALLENGE)
        ->and(app(SocialLoginService::class)->consumeState(SocialProvider::Google, $query['state']))->toBe(SOCIAL_CHALLENGE);
});

test('el redirect de Microsoft usa el proveedor registrado y pide openid y email', function () {
    socialHttpConfigure();

    $location = get('/api/auth/microsoft/redirect?code_challenge='.SOCIAL_CHALLENGE)->assertRedirect()->headers->get('Location');
    parse_str((string) parse_url($location, PHP_URL_QUERY), $query);

    expect($location)->toStartWith('https://login.microsoftonline.com/common/oauth2/v2.0/authorize')
        ->and(explode(' ', $query['scope']))->toContain('openid', 'profile', 'email')
        ->and(app(SocialLoginService::class)->consumeState(SocialProvider::Microsoft, $query['state']))->toBe(SOCIAL_CHALLENGE);
});

test('las redirecciones ignoran destinos que vengan en parámetros', function () {
    socialHttpConfigure();
    socialHttpClient();
    $external = [
        'redirect_uri' => 'https://atacante.example/robar',
        'redirect' => 'https://atacante.example/robar',
        'return_to' => 'https://atacante.example/robar',
        'next' => '//atacante.example',
        'frontend_url' => 'https://atacante.example',
    ];

    $location = get('/api/auth/google/redirect?'.http_build_query(['code_challenge' => SOCIAL_CHALLENGE, ...$external]))
        ->assertRedirect()->headers->get('Location');
    parse_str((string) parse_url($location, PHP_URL_QUERY), $query);

    expect($location)->not->toContain('atacante')
        ->and($query['redirect_uri'])->toBe('http://localhost:8000/api/auth/google/callback');

    socialHttpFakeGoogle();
    expect(socialHttpCode(socialHttpCallback(query: $external)))->toHaveLength(64);
    expect(socialHttpError(socialHttpCallback('state-inventado', $external)))->toBe('provider_error');
});

// --- callback -------------------------------------------------------------

test('el callback exitoso redirige a FRONTEND_URL con un código, nunca con el token', function () {
    socialHttpConfigure();
    $client = socialHttpClient();
    socialHttpFakeGoogle();

    $code = socialHttpCode(socialHttpCallback());

    expect($code)->toHaveLength(64)
        ->and($client->fresh()->api_token)->toBeNull()
        ->and(SocialAccount::query()->sole()->user_id)->toBe($client->id);
});

test('el callback con un state inventado o ausente no llama al proveedor', function () {
    socialHttpConfigure();
    socialHttpClient();
    Socialite::shouldReceive('driver')->never();

    expect(socialHttpError(socialHttpCallback('state-inventado')))->toBe('provider_error')
        ->and(socialHttpError(get('/api/auth/google/callback?code=codigo-del-proveedor')))->toBe('provider_error');
});

test('un state sirve una sola vez', function () {
    socialHttpConfigure();
    socialHttpClient();
    socialHttpFakeGoogle();
    $state = socialHttpState();

    socialHttpCode(socialHttpCallback($state));

    expect(socialHttpError(socialHttpCallback($state)))->toBe('provider_error');
});

test('un state de Google no sirve en el callback de Microsoft', function () {
    socialHttpConfigure();
    Socialite::shouldReceive('driver')->never();

    expect(socialHttpError(socialHttpCallback(socialHttpState('google'), provider: 'microsoft')))->toBe('provider_error');
});

test('si el usuario cancela en el proveedor no se pide su perfil y no se repite el texto del proveedor', function () {
    socialHttpConfigure();
    Socialite::shouldReceive('driver')->never();

    $response = socialHttpCallback(query: ['error' => 'access_denied', 'error_description' => 'The user denied <b>access</b>']);

    expect(socialHttpError($response))->toBe('provider_error')
        ->and((string) $response->headers->get('Location'))->not->toContain('denied');
});

test('un fallo del proveedor responde provider_error', function () {
    socialHttpConfigure();
    $provider = Mockery::mock(GoogleProvider::class);
    $provider->shouldReceive('stateless')->andReturnSelf();
    $provider->shouldReceive('user')->andThrow(new RuntimeException('Google no respondió'));
    Socialite::shouldReceive('driver')->with('google')->andReturn($provider);

    expect(socialHttpError(socialHttpCallback()))->toBe('provider_error');
});

test('sin credenciales del proveedor el callback vuelve al frontend con provider_error', function () {
    socialHttpConfigure();
    $state = socialHttpState();
    config(['services.google.client_secret' => null]);
    Socialite::shouldReceive('driver')->never();

    expect(socialHttpError(socialHttpCallback($state)))->toBe('provider_error');
});

test('el callback rechaza a un usuario que no es Client', function (UserRole $role) {
    socialHttpConfigure();
    $user = socialHttpClient(['role' => $role]);
    socialHttpFakeGoogle();
    Log::spy();

    // El frontend recibe el error genérico; el motivo real queda en el log.
    expect(socialHttpError(socialHttpCallback()))->toBe('invalid_credentials')
        ->and(SocialAccount::query()->count())->toBe(0)
        ->and($user->fresh()->api_token)->toBeNull();
    Log::shouldHaveReceived('warning')->once()->with('social_login.not_client', ['user_id' => $user->id, 'provider' => 'google']);
})->with([
    'Admin' => [UserRole::Admin],
    'Accountant' => [UserRole::Accountant],
    'Sales' => [UserRole::Sales],
    'Employee' => [UserRole::Employee],
]);

test('el callback rechaza a un Client inactivo o suspendido', function (UserStatus $status) {
    socialHttpConfigure();
    socialHttpClient(['status' => $status]);
    socialHttpFakeGoogle();

    expect(socialHttpError(socialHttpCallback()))->toBe('user_inactive');
})->with([
    'inactivo' => [UserStatus::Inactive],
    'suspendido' => [UserStatus::Suspended],
]);

test('el callback rechaza a un Client borrado, aunque ya tuviera vínculo', function () {
    socialHttpConfigure();
    $client = socialHttpClient();
    SocialAccount::query()->create(['user_id' => $client->id, 'provider' => 'google', 'provider_user_id' => 'g-1', 'email' => 'cliente@example.com']);
    $client->delete();
    socialHttpFakeGoogle();

    expect(socialHttpError(socialHttpCallback()))->toBe('account_not_found');

    // Sin vínculo, la búsqueda por correo tampoco lo encuentra.
    SocialAccount::query()->delete();
    socialHttpFakeGoogle(id: 'g-2');
    expect(socialHttpError(socialHttpCallback()))->toBe('account_not_found');
});

test('un correo sin cuenta en FacturaPro recibe código de registro y no crea usuarios', function () {
    socialHttpConfigure();
    socialHttpFakeGoogle('nadie@example.com');

    expect(socialHttpCode(socialHttpCallback()))->not->toBe('')
        ->and(User::query()->count())->toBe(0)
        ->and(SocialAccount::query()->count())->toBe(0);
});

test('un correo que Google no verificó se rechaza', function () {
    socialHttpConfigure();
    socialHttpClient();
    socialHttpFakeGoogle(verified: false);

    expect(socialHttpError(socialHttpCallback()))->toBe('email_not_verified');
});

test('un vínculo existente se encuentra por provider_user_id aunque cambie el correo', function () {
    socialHttpConfigure();
    $client = socialHttpClient();
    SocialAccount::query()->create(['user_id' => $client->id, 'provider' => 'google', 'provider_user_id' => 'g-1', 'email' => 'cliente@example.com']);
    // El correo nuevo es de otro usuario: manda el id del proveedor, no el correo.
    socialHttpClient(['email' => 'nuevo@example.com', 'company_id' => $client->company_id]);
    socialHttpFakeGoogle('nuevo@example.com');

    $response = socialHttpExchange(socialHttpCode(socialHttpCallback()))->assertOk();

    expect($response->json('user.id'))->toBe($client->id)
        ->and(SocialAccount::query()->count())->toBe(1);
});

test('Microsoft con cuenta personal entra con el correo del id_token', function () {
    socialHttpConfigure();
    $client = socialHttpClient();
    socialHttpFakeMicrosoft(['email' => 'cliente@example.com', 'tid' => SOCIAL_MS_CONSUMER_TENANT]);

    $code = socialHttpCode(socialHttpCallback(provider: 'microsoft'));

    socialHttpExchange($code)->assertOk()->assertJsonPath('user.id', $client->id);
    expect(SocialAccount::query()->sole()->provider)->toBe('microsoft');
});

test('Microsoft con cuenta de empresa entra con xms_edov verdadero', function () {
    socialHttpConfigure();
    $client = socialHttpClient();
    socialHttpFakeMicrosoft(['email' => 'cliente@example.com', 'tid' => 'inquilino-de-empresa', 'xms_edov' => true]);

    $code = socialHttpCode(socialHttpCallback(provider: 'microsoft'));

    socialHttpExchange($code)->assertOk()->assertJsonPath('user.id', $client->id);
});

test('Microsoft con cuenta de empresa sin xms_edov se rechaza', function (array $claims) {
    socialHttpConfigure();
    socialHttpClient();
    socialHttpFakeMicrosoft($claims);

    expect(socialHttpError(socialHttpCallback(provider: 'microsoft')))->toBe('email_not_verified')
        ->and(SocialAccount::query()->count())->toBe(0);
})->with([
    'sin la notificación' => [['email' => 'cliente@example.com', 'tid' => 'inquilino-de-empresa']],
    'xms_edov falso' => [['email' => 'cliente@example.com', 'tid' => 'inquilino-de-empresa', 'xms_edov' => false]],
]);

// --- exchange -------------------------------------------------------------

test('el canje devuelve token y usuario, y el token funciona en /api/user', function () {
    socialHttpConfigure();
    $client = socialHttpClient();

    $response = socialHttpLogin()->assertOk()->assertJsonPath('user.id', $client->id)->assertJsonPath('user.role', 'client');
    $token = $response->json('token');

    expect(array_keys($response->json()))->toBe(['token', 'user'])
        ->and($token)->toBeString()->toHaveLength(80)
        ->and($client->fresh()->api_token)->toBe(hash('sha256', $token))
        ->and($client->fresh()->last_login_at)->not->toBeNull();

    app('auth')->forgetGuards();
    withHeader('Authorization', 'Bearer '.$token)->getJson('/api/user')->assertOk()->assertJsonPath('user.id', $client->id);
    app('auth')->forgetGuards();
    withHeader('Authorization', 'Bearer '.$token)->getJson('/api/products')->assertOk();
});

test('el canje tiene la misma forma que POST /api/login', function () {
    socialHttpConfigure();
    socialHttpClient();

    $social = socialHttpLogin()->assertOk()->json();
    app('auth')->forgetGuards();
    $password = postJson('/api/login', ['email' => 'cliente@example.com', 'password' => 'Clave-Cliente-2026', 'portal' => 'app'])->assertOk()->json();

    expect(array_keys($social))->toBe(array_keys($password))
        ->and(array_keys($social['user']))->toBe(array_keys($password['user']))
        ->and($social['user']['id'])->toBe($password['user']['id']);
});

test('un verifier que no corresponde al challenge falla y consume el código', function () {
    socialHttpConfigure();
    $client = socialHttpClient();
    socialHttpFakeGoogle();
    $code = socialHttpCode(socialHttpCallback());

    socialHttpExchange($code, str_repeat('a', 43))
        ->assertUnprocessable()
        ->assertExactJson([
            'message' => 'El código de inicio de sesión no es válido o ya expiró.',
            'code' => 'INVALID_CODE',
        ]);

    // El verifier correcto ya no sirve: el código se consumió.
    socialHttpExchange($code)->assertUnprocessable()->assertJsonPath('code', 'INVALID_CODE');
    expect($client->fresh()->api_token)->toBeNull();
});

test('un código repetido o inventado da el mismo error genérico', function () {
    socialHttpConfigure();
    socialHttpClient();
    socialHttpFakeGoogle();
    $code = socialHttpCode(socialHttpCallback());

    socialHttpExchange($code)->assertOk();
    socialHttpExchange($code)
        ->assertUnprocessable()
        ->assertExactJson([
            'message' => 'El código de inicio de sesión no es válido o ya expiró.',
            'code' => 'INVALID_CODE',
        ]);

    socialHttpExchange('inventado')->assertUnprocessable()->assertJsonPath('code', 'INVALID_CODE');
});

test('un código vence a los 60 segundos', function () {
    socialHttpConfigure();
    socialHttpClient();
    socialHttpFakeGoogle();
    $fresh = socialHttpCode(socialHttpCallback());
    $expired = socialHttpCode(socialHttpCallback());

    $this->travel(59)->seconds();
    socialHttpExchange($fresh)->assertOk();

    $this->travel(2)->seconds();
    app('auth')->forgetGuards();
    socialHttpExchange($expired)->assertUnprocessable()->assertJsonPath('code', 'INVALID_CODE');
});

test('el canje exige code y un code_verifier bien formado', function (array $payload, array $errors) {
    socialHttpConfigure();

    postJson('/api/auth/social/exchange', $payload)->assertUnprocessable()->assertJsonValidationErrors($errors);
})->with([
    'vacío' => [[], ['code', 'code_verifier']],
    'sin verifier' => [['code' => 'abc'], ['code_verifier']],
    '42 caracteres' => [['code' => 'abc', 'code_verifier' => str_repeat('a', 42)], ['code_verifier']],
    '129 caracteres' => [['code' => 'abc', 'code_verifier' => str_repeat('a', 129)], ['code_verifier']],
    'caracteres fuera de la lista' => [['code' => 'abc', 'code_verifier' => str_repeat('a', 42).'+'], ['code_verifier']],
    'arreglo' => [['code' => 'abc', 'code_verifier' => [SOCIAL_VERIFIER]], ['code_verifier']],
]);

test('el canje acepta verifiers de 43 a 128 caracteres con . - _ ~', function () {
    socialHttpConfigure();
    socialHttpClient();
    $verifier = str_repeat('aZ09-._~', 16);
    $challenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
    socialHttpFakeGoogle();

    $code = socialHttpCode(socialHttpCallback(socialHttpState('google', $challenge)));

    expect(strlen($verifier))->toBe(128);
    socialHttpExchange($code, $verifier)->assertOk();
});

test('el canje vuelve a revisar al usuario', function (Closure $change, string $code) {
    socialHttpConfigure();
    $client = socialHttpClient();
    socialHttpFakeGoogle();
    $loginCode = socialHttpCode(socialHttpCallback());

    $change($client);

    socialHttpExchange($loginCode)->assertUnprocessable()->assertJsonPath('code', $code)->assertJsonMissingPath('token');
    expect(User::withTrashed()->find($client->id)->api_token)->toBeNull();
})->with([
    'desactivado' => [fn (User $user) => $user->forceFill(['status' => UserStatus::Inactive])->save(), 'USER_INACTIVE'],
    'cambió de rol' => [fn (User $user) => $user->forceFill(['role' => UserRole::Sales])->save(), 'INVALID_CREDENTIALS'],
    'borrado' => [fn (User $user) => $user->delete(), 'ACCOUNT_NOT_FOUND'],
]);

test('si el usuario ya no es Client, el canje responde el mismo mensaje que credenciales incorrectas', function () {
    socialHttpConfigure();
    $client = socialHttpClient();
    socialHttpFakeGoogle();
    $loginCode = socialHttpCode(socialHttpCallback());
    $client->forceFill(['role' => UserRole::Admin])->save();

    socialHttpExchange($loginCode)->assertUnprocessable()->assertExactJson([
        'message' => 'Las credenciales proporcionadas son incorrectas.',
        'code' => 'INVALID_CREDENTIALS',
    ]);
});

test('el canje tiene límite de 10 intentos por minuto', function () {
    foreach (range(1, 10) as $attempt) {
        socialHttpExchange('inventado')->assertUnprocessable();
    }

    socialHttpExchange('inventado')->assertStatus(429);
});

// --- contraseña temporal (must_change_password) -----------------------------

function socialHttpPendingResetToken(string $email): void
{
    DB::table('password_reset_tokens')->insert([
        'email' => $email,
        'token' => Hash::make('enlace-viejo'),
        'created_at' => now(),
    ]);
}

test('con contraseña temporal el canje la descarta, quita la bandera, borra la recuperación y audita', function () {
    socialHttpConfigure();
    $client = socialHttpClient(['must_change_password' => true]);
    $temporaryHash = $client->password;
    socialHttpPendingResetToken('cliente@example.com');
    socialHttpPendingResetToken('otra@example.com');

    $response = socialHttpLogin()->assertOk()->assertJsonPath('user.must_change_password', false);
    $token = $response->json('token');
    $client->refresh();

    expect($client->must_change_password)->toBeFalse()
        ->and($client->password)->not->toBe($temporaryHash)
        ->and(Hash::check('Clave-Cliente-2026', $client->password))->toBeFalse()
        ->and($client->password_changed_at)->not->toBeNull()
        ->and($client->api_token)->toBe(hash('sha256', $token))
        ->and(DB::table('password_reset_tokens')->where('email', 'cliente@example.com')->exists())->toBeFalse()
        // Solo se borran los del usuario.
        ->and(DB::table('password_reset_tokens')->where('email', 'otra@example.com')->exists())->toBeTrue()
        // La contraseña nueva no viaja en la respuesta.
        ->and($response->json('user'))->not->toHaveKey('password');

    $audit = AuditLog::query()->sole();
    expect($audit->action)->toBe('temporary_password_discarded')
        ->and($audit->user_id)->toBe($client->id)
        ->and($audit->actor_id)->toBe($client->id)
        ->and($audit->company_id)->toBe($client->company_id)
        ->and($audit->metadata)->toBe(['source' => 'social_login', 'provider' => 'google']);

    // password.current ya no lo bloquea.
    app('auth')->forgetGuards();
    withHeader('Authorization', 'Bearer '.$token)->getJson('/api/products')->assertOk();
});

test('tras el canje la contraseña temporal ya no sirve en POST /api/login', function () {
    socialHttpConfigure();
    socialHttpClient(['must_change_password' => true]);

    // Antes del login social, la temporal sí funcionaba.
    postJson('/api/login', ['email' => 'cliente@example.com', 'password' => 'Clave-Cliente-2026', 'portal' => 'app'])->assertOk();
    app('auth')->forgetGuards();

    $socialToken = socialHttpLogin()->assertOk()->json('token');
    app('auth')->forgetGuards();

    // /api/login responde credenciales inválidas con 422 (así está desde la 6.32).
    postJson('/api/login', ['email' => 'cliente@example.com', 'password' => 'Clave-Cliente-2026', 'portal' => 'app'])
        ->assertUnprocessable()
        ->assertJsonPath('errors.email.0', 'Las credenciales proporcionadas son incorrectas.')
        ->assertJsonMissingPath('token');

    // El intento fallido no toca la sesión social.
    app('auth')->forgetGuards();
    withHeader('Authorization', 'Bearer '.$socialToken)->getJson('/api/products')->assertOk();
});

test('sin contraseña temporal el canje no toca la contraseña ni la recuperación', function () {
    socialHttpConfigure();
    $client = socialHttpClient();
    $hash = $client->password;
    socialHttpPendingResetToken('cliente@example.com');

    socialHttpLogin()->assertOk()->assertJsonPath('user.must_change_password', false);
    $client->refresh();

    expect($client->password)->toBe($hash)
        ->and($client->password_changed_at)->toBeNull()
        ->and(DB::table('password_reset_tokens')->where('email', 'cliente@example.com')->exists())->toBeTrue()
        ->and(AuditLog::query()->count())->toBe(0);

    app('auth')->forgetGuards();
    postJson('/api/login', ['email' => 'cliente@example.com', 'password' => 'Clave-Cliente-2026', 'portal' => 'app'])->assertOk();
});

test('después de descartar la temporal, la recuperación por correo sigue funcionando', function () {
    socialHttpConfigure();
    Notification::fake();
    $client = socialHttpClient(['must_change_password' => true]);
    socialHttpLogin()->assertOk();
    app('auth')->forgetGuards();

    postJson('/api/password/forgot', ['email' => 'cliente@example.com'])->assertStatus(202);

    $resetToken = null;
    Notification::assertSentTo($client, ResetPasswordNotification::class, function (ResetPasswordNotification $notification) use ($client, &$resetToken): bool {
        parse_str(explode('#', $notification->toMail($client)->actionUrl, 2)[1], $params);
        $resetToken = $params['token'];

        return true;
    });

    postJson('/api/password/reset', [
        'email' => 'cliente@example.com',
        'token' => $resetToken,
        'password' => 'Nueva-Clave-2026A',
        'password_confirmation' => 'Nueva-Clave-2026A',
    ])->assertOk();

    app('auth')->forgetGuards();
    postJson('/api/login', ['email' => 'cliente@example.com', 'password' => 'Nueva-Clave-2026A', 'portal' => 'app'])
        ->assertOk()
        ->assertJsonPath('user.must_change_password', false);
});

// --- vínculo existente con otra cuenta del proveedor --------------------------

test('otra cuenta del proveedor con el mismo correo no reemplaza el vínculo', function () {
    socialHttpConfigure();
    $client = socialHttpClient();
    SocialAccount::query()->create(['user_id' => $client->id, 'provider' => 'google', 'provider_user_id' => 'g-original', 'email' => 'cliente@example.com']);
    Log::spy();
    socialHttpFakeGoogle(id: 'g-otra');

    expect(socialHttpError(socialHttpCallback()))->toBe('account_conflict')
        ->and(SocialAccount::query()->sole()->provider_user_id)->toBe('g-original')
        ->and($client->fresh()->api_token)->toBeNull();

    Log::shouldHaveReceived('warning')->once()->withArgs(
        fn (string $message, array $context): bool => $message === 'social_login.account_conflict'
            && $context === ['user_id' => $client->id, 'provider' => 'google']
    );
});

test('el vínculo con otro proveedor no genera conflicto', function () {
    socialHttpConfigure();
    $client = socialHttpClient();
    SocialAccount::query()->create(['user_id' => $client->id, 'provider' => 'microsoft', 'provider_user_id' => 'ms-1', 'email' => 'cliente@example.com']);
    socialHttpFakeGoogle();

    socialHttpExchange(socialHttpCode(socialHttpCallback()))->assertOk()->assertJsonPath('user.id', $client->id);
    expect(SocialAccount::query()->count())->toBe(2);
});

// --- límite de peticiones ---------------------------------------------------

test('redirect y callback admiten 20 peticiones por minuto por IP', function () {
    socialHttpConfigure();
    Socialite::shouldReceive('driver')->never();

    foreach (range(1, 10) as $attempt) {
        get('/api/auth/google/redirect')->assertUnprocessable();
        get('/api/auth/google/callback?state=inventado')->assertRedirect();
    }

    get('/api/auth/google/redirect')->assertStatus(429);
    get('/api/auth/microsoft/callback?state=inventado')->assertStatus(429);

    // Otra IP tiene su propio contador, y el login con contraseña no se ve afectado.
    $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.2'])->get('/api/auth/google/redirect')->assertUnprocessable();
    postJson('/api/login', ['email' => 'nadie@example.com', 'password' => 'x', 'portal' => 'app'])->assertUnprocessable();

    $this->travel(61)->seconds();
    get('/api/auth/google/redirect')->assertUnprocessable();
});

test('el login con contraseña sigue igual, también para un Client', function () {
    $client = socialHttpClient();

    $response = postJson('/api/login', ['email' => 'cliente@example.com', 'password' => 'Clave-Cliente-2026', 'portal' => 'app'])
        ->assertOk()
        ->assertJsonPath('user.email', 'cliente@example.com');
    $token = $response->json('token');

    expect(array_keys($response->json()))->toBe(['token', 'user'])
        ->and($token)->toHaveLength(80)
        ->and($client->fresh()->api_token)->toBe(hash('sha256', $token))
        ->and(SocialAccount::query()->count())->toBe(0);

    app('auth')->forgetGuards();
    postJson('/api/login', ['email' => 'cliente@example.com', 'password' => 'equivocada', 'portal' => 'app'])
        ->assertUnprocessable()
        ->assertJsonPath('errors.email.0', 'Las credenciales proporcionadas son incorrectas.');
});

test('el login social reemplaza el token del login con contraseña, igual que un segundo login', function () {
    socialHttpConfigure();
    socialHttpClient();
    $passwordToken = postJson('/api/login', ['email' => 'cliente@example.com', 'password' => 'Clave-Cliente-2026', 'portal' => 'app'])->json('token');
    app('auth')->forgetGuards();

    $socialToken = socialHttpLogin()->json('token');
    app('auth')->forgetGuards();

    withHeader('Authorization', 'Bearer '.$passwordToken)->getJson('/api/user')->assertUnauthorized();
    app('auth')->forgetGuards();
    withHeader('Authorization', 'Bearer '.$socialToken)->getJson('/api/user')->assertOk();
});

test('GET /api/login lleva a la pantalla de login de FRONTEND_URL', function () {
    config(['app.frontend_url' => SOCIAL_FRONTEND.'/']);

    get('/api/login')->assertRedirect(SOCIAL_FRONTEND.'/login');
});
