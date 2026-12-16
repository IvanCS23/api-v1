<?php

use App\Enums\LoginPortal;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Models\Company;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;

use function Pest\Laravel\postJson;
use function Pest\Laravel\withHeader;

/*
 * Portales de login separados (app y admin) sin revelar el rol: con la
 * contraseña correcta en el portal equivocado, la respuesta es la misma que
 * con una contraseña incorrecta y la cuenta no cambia en nada.
 */

const PORTAL_PASSWORD = 'Clave-Portal-2026';
const PORTAL_GENERIC_ERROR = 'Las credenciales proporcionadas son incorrectas.';

function portalUser(UserRole $role, array $attributes = []): User
{
    return User::factory()->create(array_merge([
        'company_id' => Company::factory()->create()->id,
        'role' => $role,
        'email' => 'portal@example.com',
        'password' => PORTAL_PASSWORD,
    ], $attributes));
}

function portalLogin(mixed $portal, string $password = PORTAL_PASSWORD)
{
    app('auth')->forgetGuards();

    return postJson('/api/login', ['email' => 'portal@example.com', 'password' => $password, 'portal' => $portal]);
}

/** La fila completa tal como está en la base de datos. */
function portalUserRow(User $user): array
{
    return (array) DB::table('users')->where('id', $user->id)->first();
}

dataset('portal correcto', [
    'admin en admin' => [UserRole::Admin, 'admin'],
    'client en app' => [UserRole::Client, 'app'],
    'accountant en app' => [UserRole::Accountant, 'app'],
    'sales en app' => [UserRole::Sales, 'app'],
    'employee en app' => [UserRole::Employee, 'app'],
]);

dataset('portal equivocado', [
    'admin en app' => [UserRole::Admin, 'app'],
    'client en admin' => [UserRole::Client, 'admin'],
    'accountant en admin' => [UserRole::Accountant, 'admin'],
    'sales en admin' => [UserRole::Sales, 'admin'],
    'employee en admin' => [UserRole::Employee, 'admin'],
]);

test('cada rol pertenece exactamente a un portal', function (UserRole $role) {
    $portals = array_filter(LoginPortal::cases(), fn (LoginPortal $portal) => $portal->allows($role));

    expect($portals)->toHaveCount(1);
})->with(UserRole::cases());

test('cada rol entra por su portal', function (UserRole $role, string $portal) {
    $user = portalUser($role);

    $token = portalLogin($portal)->assertOk()->assertJsonPath('user.id', $user->id)->json('token');

    expect($user->fresh()->api_token)->toBe(hash('sha256', $token))
        ->and($user->fresh()->last_login_at)->not->toBeNull();
})->with('portal correcto');

test('con el portal equivocado la respuesta es idéntica a la de una contraseña incorrecta', function (UserRole $role, string $portal) {
    portalUser($role);

    $wrongPassword = portalLogin($portal, 'equivocada');
    $wrongPortal = portalLogin($portal);

    $wrongPortal->assertStatus(422)->assertExactJson([
        'message' => PORTAL_GENERIC_ERROR,
        'errors' => ['email' => [PORTAL_GENERIC_ERROR]],
    ]);
    expect($wrongPortal->status())->toBe($wrongPassword->status())
        ->and($wrongPortal->getContent())->toBe($wrongPassword->getContent())
        ->and($wrongPortal->headers->keys())->toEqualCanonicalizing($wrongPassword->headers->keys());
})->with('portal equivocado');

test('con el portal equivocado la cuenta no cambia y su sesión abierta sigue funcionando', function (UserRole $role, string $portal) {
    $user = portalUser($role);
    $plain = 'sesion-abierta';
    // Hash con otro costo: un login normal lo volvería a generar.
    DB::table('users')->where('id', $user->id)->update([
        'api_token' => hash('sha256', $plain),
        'password' => Hash::make(PORTAL_PASSWORD, ['rounds' => 5]),
        'remember_token' => 'recordado',
        'last_login_at' => '2026-01-01 00:00:00',
        'last_login_ip' => '10.0.0.1',
    ]);
    $before = portalUserRow($user);
    expect(Hash::needsRehash($before['password']))->toBeTrue();

    portalLogin($portal)->assertUnprocessable();

    expect(portalUserRow($user))->toBe($before);
    app('auth')->forgetGuards();
    withHeader('Authorization', 'Bearer '.$plain)->getJson('/api/user')->assertOk()->assertJsonPath('user.id', $user->id);
})->with('portal equivocado');

test('una cuenta inactiva, suspendida o con contraseña temporal no revela su estado en el portal equivocado', function (array $attributes) {
    portalUser(UserRole::Client, $attributes);

    expect(portalLogin('admin')->assertUnprocessable()->getContent())
        ->toBe(portalLogin('admin', 'equivocada')->assertUnprocessable()->getContent());
})->with([
    'inactiva' => [['status' => UserStatus::Inactive]],
    'suspendida' => [['status' => UserStatus::Suspended]],
    'contraseña temporal' => [['must_change_password' => true]],
]);

test('en su portal, una cuenta inactiva o suspendida recibe el mensaje de siempre', function (UserStatus $status) {
    portalUser(UserRole::Admin, ['status' => $status]);

    portalLogin('admin')->assertUnprocessable()
        ->assertJsonPath('errors.email.0', 'Esta cuenta se encuentra desactivada. Contacta a un administrador.');
})->with([
    'inactiva' => [UserStatus::Inactive],
    'suspendida' => [UserStatus::Suspended],
]);

test('en su portal, la contraseña temporal entra con la bandera de siempre', function () {
    portalUser(UserRole::Admin, ['must_change_password' => true]);

    portalLogin('admin')->assertOk()->assertJsonPath('user.must_change_password', true);
});

test('el portal equivocado sólo registra user_id y portal en el log', function () {
    $user = portalUser(UserRole::Sales);
    Log::spy();

    portalLogin('admin')->assertUnprocessable();

    Log::shouldHaveReceived('warning')->once()->with('auth.portal_mismatch', ['user_id' => $user->id, 'portal' => 'admin']);
});

test('una contraseña incorrecta no registra auth.portal_mismatch', function () {
    portalUser(UserRole::Sales);
    Log::spy();

    portalLogin('admin', 'equivocada')->assertUnprocessable();

    Log::shouldNotHaveReceived('warning');
});

test('el limitador cuenta igual la contraseña incorrecta y el portal equivocado', function () {
    portalUser(UserRole::Client);

    foreach (range(1, 5) as $attempt) {
        $wrongPassword = portalLogin('admin', 'equivocada')->assertUnprocessable();
        $wrongPortal = portalLogin('admin')->assertUnprocessable();

        expect((int) $wrongPassword->headers->get('X-RateLimit-Remaining'))->toBe(10 - (2 * $attempt - 1))
            ->and((int) $wrongPortal->headers->get('X-RateLimit-Remaining'))->toBe(10 - 2 * $attempt);
    }

    portalLogin('admin')->assertStatus(429);
});

test('sin portal o con uno fuera de la lista responde 422 de validación y no inicia sesión', function (array $portal) {
    $user = portalUser(UserRole::Client);

    postJson('/api/login', ['email' => 'portal@example.com', 'password' => PORTAL_PASSWORD, ...$portal])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['portal'])
        ->assertJsonMissingValidationErrors(['email']);

    expect($user->fresh()->api_token)->toBeNull();
})->with([
    'faltante' => [[]],
    'nulo' => [['portal' => null]],
    'vacío' => [['portal' => '']],
    'desconocido' => [['portal' => 'cliente']],
    'mayúsculas' => [['portal' => 'ADMIN']],
    'arreglo' => [['portal' => ['admin']]],
]);
