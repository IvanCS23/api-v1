<?php

use App\Enums\CompanyPacSetupStatus;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Models\ClientPackage;
use App\Models\Company;
use App\Models\User;
use App\Notifications\VerifyEmailNotification;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;

/*
 * Registro de clientes con correo: POST /api/register crea la empresa (sin
 * datos fiscales), el usuario client activo sin verificar (la prueba la
 * activa después el cliente); envía el enlace de verificación en cola y
 * devuelve el token como el login.
 */

const REGISTER_FRONTEND = 'http://127.0.0.1:3000';

beforeEach(function () {
    config(['app.frontend_url' => REGISTER_FRONTEND]);
    Notification::fake();
});

function registrationPayload(array $overrides = []): array
{
    return array_merge([
        'first_name' => 'Ana María',
        'last_name' => 'López Ruiz',
        'email' => 'ana@example.com',
        'phone' => '5512345678',
        'password' => 'Facturas-Seguras-2026!',
        'password_confirmation' => 'Facturas-Seguras-2026!',
        'accepted_terms' => true,
    ], $overrides);
}

/** Token del enlace del correo (lo que viene después de #token=). */
function registrationMailedToken(User $user): string
{
    $token = null;
    Notification::assertSentTo($user, VerifyEmailNotification::class, function (VerifyEmailNotification $notification) use (&$token): bool {
        $token = $notification->token;

        return true;
    });

    return (string) $token;
}

test('registro exitoso: empresa sin datos fiscales, client activo sin verificar, sin prueba y con token de sesión', function () {
    $response = $this->postJson('/api/register', registrationPayload(['email' => '  Ana@Example.com ']))
        ->assertCreated()
        ->assertJsonStructure(['token', 'user' => ['id', 'email', 'role', 'company']])
        ->assertJsonPath('user.role', 'client')
        ->assertJsonPath('user.email', 'ana@example.com')
        ->assertJsonPath('user.email_verified_at', null);

    $user = User::query()->where('email', 'ana@example.com')->sole();
    $company = Company::query()->findOrFail($user->company_id);

    expect($user->role)->toBe(UserRole::Client)
        ->and($user->status)->toBe(UserStatus::Active)
        ->and($user->email_verified_at)->toBeNull()
        ->and($user->accepted_terms_at)->not->toBeNull()
        ->and($user->name)->toBe('Ana María López Ruiz')
        ->and($user->phone)->toBe('5512345678')
        ->and($user->must_change_password)->toBeFalse()
        ->and(Hash::check('Facturas-Seguras-2026!', $user->password))->toBeTrue()
        ->and($company->trade_name)->toBe('Ana María López Ruiz')
        ->and($company->email)->toBe('ana@example.com')
        ->and($company->rfc)->toBeNull()
        ->and($company->legal_name)->toBeNull()
        ->and($company->fiscal_regime)->toBeNull()
        ->and($company->pac_setup_status)->toBe(CompanyPacSetupStatus::Pending)
        ->and($company->facturapiOrganization)->toBeNull();

    // La prueba ya no se otorga al registrarse: POST /api/billing/trial/activate.
    expect(ClientPackage::query()->count())->toBe(0)
        ->and(DB::table('orders')->count())->toBe(0)
        ->and(DB::table('company_trials')->count())->toBe(0);

    // El token devuelto sirve como el del login.
    $this->withToken($response->json('token'))->getJson('/api/user')->assertOk()->assertJsonPath('user.id', $user->id);
});

test('el correo de verificación va en cola con el token después de # y se guarda hasheado', function () {
    $this->postJson('/api/register', registrationPayload())->assertCreated();
    $user = User::query()->where('email', 'ana@example.com')->sole();

    $token = registrationMailedToken($user);
    $notification = new VerifyEmailNotification($token);
    $url = $notification->toMail($user)->actionUrl;

    expect($notification)->toBeInstanceOf(ShouldQueue::class)
        ->and($url)->toBe(REGISTER_FRONTEND.'/verificar-correo#token='.$token)
        ->and(strlen($token))->toBeGreaterThanOrEqual(40)
        ->and(DB::table('email_verification_tokens')->where('user_id', $user->id)->value('token_hash'))->toBe(hash('sha256', $token))
        ->and(DB::table('email_verification_tokens')->where('token_hash', $token)->exists())->toBeFalse();
});

test('correo ya registrado: 422 con el mensaje acordado, sin crear nada', function () {
    User::factory()->create(['email' => 'ana@example.com']);
    $companies = Company::query()->count();

    $this->postJson('/api/register', registrationPayload(['email' => 'ANA@example.com']))
        ->assertUnprocessable()
        ->assertJsonPath('errors.email.0', 'Ese correo ya tiene cuenta. Inicia sesión.');

    expect(Company::query()->count())->toBe($companies)
        ->and(User::query()->where('email', 'ana@example.com')->count())->toBe(1);
    Notification::assertNothingSent();
});

test('el correo de un usuario borrado sigue ocupado: 422 con el mensaje acordado', function () {
    User::factory()->create(['email' => 'ana@example.com'])->delete();

    $this->postJson('/api/register', registrationPayload(['email' => 'ana@example.com']))
        ->assertUnprocessable()
        ->assertJsonPath('errors.email.0', 'Ese correo ya tiene cuenta. Inicia sesión.');
});

test('contraseña débil o sin confirmar: 422 con las reglas de la 6.32', function (array $override, string $field) {
    $this->postJson('/api/register', registrationPayload($override))
        ->assertUnprocessable()
        ->assertJsonValidationErrors([$field]);

    expect(User::query()->where('email', 'ana@example.com')->exists())->toBeFalse();
})->with([
    'corta' => [['password' => 'abc', 'password_confirmation' => 'abc'], 'password'],
    'sin confirmar' => [['password_confirmation' => 'Otra-Clave-2026!'], 'password'],
]);

test('sin aceptar términos: 422', function (array $override) {
    $this->postJson('/api/register', registrationPayload($override))
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['accepted_terms']);

    expect(User::query()->where('email', 'ana@example.com')->exists())->toBeFalse();
})->with([
    'false' => [['accepted_terms' => false]],
    'ausente' => [['accepted_terms' => null]],
]);

test('campos obligatorios: nombres, apellidos, correo y teléfono', function () {
    $this->postJson('/api/register', [])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['first_name', 'last_name', 'email', 'phone', 'password', 'accepted_terms']);
});

test('límite: 5 registros por hora por IP', function () {
    RateLimiter::clear('registration|ip|127.0.0.1');

    foreach (range(1, 5) as $i) {
        $this->postJson('/api/register', registrationPayload(['email' => "persona{$i}@example.com"]))->assertCreated();
    }

    $this->postJson('/api/register', registrationPayload(['email' => 'persona6@example.com']))->assertStatus(429);
    expect(User::query()->where('email', 'persona6@example.com')->exists())->toBeFalse();
});

test('si otra empresa ya usa ese correo de contacto, la nueva queda sin correo de empresa', function () {
    Company::factory()->create(['email' => 'ana@example.com']);

    $this->postJson('/api/register', registrationPayload())->assertCreated();

    $user = User::query()->where('email', 'ana@example.com')->sole();
    expect(Company::query()->findOrFail($user->company_id)->email)->toBeNull();
});

test('quien se registró inicia sesión con su contraseña', function () {
    $this->postJson('/api/register', registrationPayload())->assertCreated();

    $this->postJson('/api/login', ['email' => 'ana@example.com', 'password' => 'Facturas-Seguras-2026!', 'portal' => 'app'])
        ->assertOk()
        ->assertJsonPath('user.role', 'client');
});

// ---------------- Verificación del correo ----------------

test('token válido: verifica el correo y el token deja de existir', function () {
    $this->postJson('/api/register', registrationPayload())->assertCreated();
    $user = User::query()->where('email', 'ana@example.com')->sole();
    $token = registrationMailedToken($user);

    $this->postJson('/api/email/verify', ['token' => $token])
        ->assertOk()
        ->assertJsonPath('verified', true);

    expect($user->fresh()->email_verified_at)->not->toBeNull()
        ->and(DB::table('email_verification_tokens')->where('user_id', $user->id)->count())->toBe(0);
});

test('token reusado: 422 EMAIL_VERIFICATION_INVALID', function () {
    $this->postJson('/api/register', registrationPayload())->assertCreated();
    $user = User::query()->where('email', 'ana@example.com')->sole();
    $token = registrationMailedToken($user);

    $this->postJson('/api/email/verify', ['token' => $token])->assertOk();
    $this->postJson('/api/email/verify', ['token' => $token])
        ->assertUnprocessable()
        ->assertJsonPath('code', 'EMAIL_VERIFICATION_INVALID');
});

test('token vencido (más de 24 horas): 422 y el correo sigue sin verificar', function () {
    $this->postJson('/api/register', registrationPayload())->assertCreated();
    $user = User::query()->where('email', 'ana@example.com')->sole();
    $token = registrationMailedToken($user);

    $this->travel(24)->hours();
    $this->travel(1)->minutes();

    $this->postJson('/api/email/verify', ['token' => $token])
        ->assertUnprocessable()
        ->assertJsonPath('code', 'EMAIL_VERIFICATION_INVALID');

    expect($user->fresh()->email_verified_at)->toBeNull();
});

test('token inventado o vacío: 422', function () {
    $this->postJson('/api/email/verify', ['token' => str_repeat('a', 64)])
        ->assertUnprocessable()
        ->assertJsonPath('code', 'EMAIL_VERIFICATION_INVALID');
    $this->postJson('/api/email/verify', [])->assertUnprocessable();
});

test('reenvío: exige sesión, manda otro enlace e invalida el anterior', function () {
    $this->postJson('/api/email/verification-notification')->assertUnauthorized();

    $this->postJson('/api/register', registrationPayload())->assertCreated();
    $user = User::query()->where('email', 'ana@example.com')->sole();
    $first = registrationMailedToken($user);
    Notification::fake();

    $this->actingAs($user, 'api')->postJson('/api/email/verification-notification')->assertStatus(202);
    $second = registrationMailedToken($user);

    expect($second)->not->toBe($first);
    $this->postJson('/api/email/verify', ['token' => $first])->assertUnprocessable();
    $this->postJson('/api/email/verify', ['token' => $second])->assertOk();
});

test('reenvío con límite: 1 por minuto y 5 por hora por usuario', function () {
    $user = User::factory()->client()->unverified()->create();

    $this->actingAs($user, 'api')->postJson('/api/email/verification-notification')->assertStatus(202);
    $this->actingAs($user, 'api')->postJson('/api/email/verification-notification')->assertStatus(429);

    foreach (range(2, 5) as $i) {
        $this->travel(61)->seconds();
        $this->actingAs($user, 'api')->postJson('/api/email/verification-notification')->assertStatus(202);
    }

    $this->travel(61)->seconds();
    $this->actingAs($user, 'api')->postJson('/api/email/verification-notification')->assertStatus(429);
    Notification::assertSentToTimes($user, VerifyEmailNotification::class, 5);
});

test('reenvío con el correo ya verificado: no manda nada', function () {
    $user = User::factory()->client()->create();

    $this->actingAs($user, 'api')->postJson('/api/email/verification-notification')
        ->assertOk()
        ->assertJsonPath('already_verified', true);

    Notification::assertNothingSent();
});
