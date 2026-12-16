<?php

namespace App\Services\Auth;

use App\Enums\SocialProvider;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Exceptions\SocialLoginException;
use App\Exceptions\SocialSignupRequired;
use App\Models\SocialAccount;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Laravel\Socialite\Contracts\User as SocialiteUser;

/**
 * Reglas del login social (Google y Microsoft):
 *
 * - Entran usuarios que ya existen. El login social no crea usuarios:
 *   registro de clientes — si el correo verificado no tiene cuenta, el
 *   callback entrega un código de registro (ticket de 10 min atado al mismo
 *   code_challenge) y la cuenta la crea POST /api/register/social.
 * - Solo el rol Client puede entrar por esta vía; los demás roles siguen
 *   con correo y contraseña. El frontend recibe el error genérico de
 *   credenciales incorrectas; el motivo real queda en el log.
 * - El correo debe venir verificado por el proveedor. En Microsoft, una
 *   cuenta de empresa necesita la notificación `xms_edov` (el dominio del
 *   correo es de esa empresa); sin ella se rechaza.
 * - La API no pone el token en la URL: el callback entrega un código de un
 *   solo uso (60 s) que el frontend cambia por el token en un POST.
 * - El canje está atado al navegador que empezó el login (PKCE simple,
 *   S256): Next.js manda el `code_challenge` en el redirect y el
 *   `code_verifier` en el canje. Un código robado o inyectado en otra
 *   pestaña no sirve sin el verifier, que nunca sale del navegador.
 */
final class SocialLoginService
{
    private const STATE_TTL_SECONDS = 600;

    private const CODE_TTL_SECONDS = 60;

    /** Registro de clientes: vigencia del ticket de registro. */
    private const SIGNUP_TTL_SECONDS = 600;

    private const LOCK_SECONDS = 5;

    /** Inquilino fijo de las cuentas personales de Microsoft (Outlook, Hotmail). */
    private const MICROSOFT_CONSUMER_TENANT = '9188040d-6c67-4c5b-b112-36a304b66dad';

    /**
     * `state` de OAuth: protege el callback contra CSRF. Las rutas de API no
     * tienen sesión, así que se guarda en caché junto con el challenge del
     * navegador y se usa una sola vez.
     */
    public function createState(SocialProvider $provider, string $codeChallenge): string
    {
        $state = Str::random(40);

        Cache::put($this->stateKey($state), [
            'provider' => $provider->value,
            'challenge' => $codeChallenge,
        ], self::STATE_TTL_SECONDS);

        return $state;
    }

    /**
     * Consume el state (aunque sea de otro proveedor) y devuelve el challenge
     * que se guardó con él, o null si no existe, venció o no corresponde.
     */
    public function consumeState(SocialProvider $provider, mixed $state): ?string
    {
        if (! is_string($state) || $state === '') {
            return null;
        }

        $stored = $this->pullOnce($this->stateKey($state));

        if (! is_array($stored) || ($stored['provider'] ?? null) !== $provider->value) {
            return null;
        }

        return is_string($stored['challenge'] ?? null) ? $stored['challenge'] : null;
    }

    /** `code_challenge` S256: base64url sin relleno del SHA-256 del verifier. */
    public static function challengeFor(string $codeVerifier): string
    {
        return rtrim(strtr(base64_encode(hash('sha256', $codeVerifier, true)), '+/', '-_'), '=');
    }

    /**
     * @throws SocialLoginException
     */
    public function resolveUser(SocialProvider $provider, SocialiteUser $socialUser): User
    {
        $providerUserId = (string) $socialUser->getId();

        if ($providerUserId === '') {
            throw new SocialLoginException('provider_error');
        }

        $email = $this->verifiedEmail($provider, $socialUser);

        $linked = SocialAccount::query()
            ->where('provider', $provider->value)
            ->where('provider_user_id', $providerUserId)
            ->first();

        if ($linked !== null) {
            $user = $linked->user;
            $this->assertCanLogin($user, $provider);

            $linked->forceFill(['email' => $email, 'last_used_at' => now()])->save();

            return $user;
        }

        if ($email === null) {
            throw new SocialLoginException('email_not_verified');
        }

        // Registro de clientes: nadie tiene ese correo verificado. Un usuario
        // borrado conserva el correo (índice único): no se ofrece registro.
        if (! User::withTrashed()->whereRaw('LOWER(email) = ?', [$email])->exists()) {
            throw new SocialSignupRequired(new SocialSignupProfile(
                $provider,
                $providerUserId,
                $email,
                mb_substr(trim((string) $socialUser->getName()), 0, 200),
            ));
        }

        $user = $this->findUserByEmail($email);
        $this->assertCanLogin($user, $provider);

        // El usuario ya tiene otra cuenta de este proveedor (otro id con el
        // mismo correo verificado): el vínculo no se reemplaza.
        if (SocialAccount::query()->where('user_id', $user->id)->where('provider', $provider->value)->exists()) {
            Log::warning('social_login.account_conflict', ['user_id' => $user->id, 'provider' => $provider->value]);

            throw new SocialLoginException('account_conflict');
        }

        SocialAccount::query()->create([
            'user_id' => $user->id,
            'provider' => $provider->value,
            'provider_user_id' => $providerUserId,
            'email' => $email,
            'last_used_at' => now(),
        ]);

        return $user;
    }

    public function createLoginCode(User $user, SocialProvider $provider, string $codeChallenge): string
    {
        $code = Str::random(64);

        Cache::put($this->codeKey($code), [
            'user_id' => $user->getKey(),
            'provider' => $provider->value,
            'challenge' => $codeChallenge,
        ], self::CODE_TTL_SECONDS);

        return $code;
    }

    /**
     * Registro de clientes: guarda el ticket de registro (10 min, un solo
     * uso, atado al challenge del navegador) y devuelve un código de 60 s,
     * igual que el de login, para el callback. El correo y el nombre nunca
     * viajan por la URL.
     */
    public function createSignupCode(SocialSignupProfile $profile, string $codeChallenge): string
    {
        $ticket = Str::random(64);

        Cache::put($this->signupKey($ticket), [
            'provider' => $profile->provider->value,
            'provider_user_id' => $profile->providerUserId,
            'email' => $profile->email,
            'name' => $profile->name,
            'challenge' => $codeChallenge,
        ], self::SIGNUP_TTL_SECONDS);

        $code = Str::random(64);

        Cache::put($this->codeKey($code), [
            'type' => 'signup',
            'ticket' => $ticket,
            'provider' => $profile->provider->value,
            'challenge' => $codeChallenge,
        ], self::CODE_TTL_SECONDS);

        return $code;
    }

    /**
     * Registro de clientes: consume el ticket (siempre, aun con un verifier
     * equivocado) y devuelve lo que confirmó el proveedor.
     *
     * @throws SocialLoginException invalid_signup_token
     */
    public function consumeSignupTicket(string $ticket, string $codeVerifier): SocialSignupProfile
    {
        $stored = $this->pullOnce($this->signupKey($ticket));

        if (! is_array($stored)
            || ! is_string($stored['challenge'] ?? null)
            || ! hash_equals($stored['challenge'], self::challengeFor($codeVerifier))
            || ($provider = SocialProvider::tryFrom((string) ($stored['provider'] ?? ''))) === null
            || ! is_string($stored['email'] ?? null)
            || ! is_string($stored['provider_user_id'] ?? null)) {
            throw new SocialLoginException('invalid_signup_token');
        }

        return new SocialSignupProfile($provider, $stored['provider_user_id'], $stored['email'], (string) ($stored['name'] ?? ''));
    }

    /**
     * Cambia el código por el usuario si el verifier corresponde al challenge
     * del navegador que empezó el login. El código se consume siempre, aun
     * con un verifier equivocado, y todos los fallos dan el mismo error.
     *
     * Registro de clientes: un código de registro devuelve el ticket (el
     * ticket sigue vigente hasta POST /api/register/social).
     *
     * @throws SocialLoginException
     */
    public function consumeLoginCode(string $code, string $codeVerifier): SocialLoginGrant|SocialSignupTicket
    {
        $stored = $this->pullOnce($this->codeKey($code));

        if (! is_array($stored)
            || ! is_string($stored['challenge'] ?? null)
            || ! hash_equals($stored['challenge'], self::challengeFor($codeVerifier))
            || SocialProvider::tryFrom((string) ($stored['provider'] ?? '')) === null) {
            throw new SocialLoginException('invalid_code');
        }

        if (($stored['type'] ?? null) === 'signup') {
            $ticket = (string) ($stored['ticket'] ?? '');
            $profile = Cache::get($this->signupKey($ticket));

            if (! is_array($profile) || ! is_string($profile['email'] ?? null)) {
                throw new SocialLoginException('invalid_code');
            }

            return new SocialSignupTicket($ticket, $profile['email'], (string) ($profile['name'] ?? ''));
        }

        $user = User::query()->find($stored['user_id'] ?? null);

        // Se vuelve a revisar: el usuario pudo desactivarse, borrarse o
        // cambiar de rol entre el callback y el canje.
        $provider = SocialProvider::from($stored['provider']);
        $this->assertCanLogin($user, $provider);

        return new SocialLoginGrant($user, $provider);
    }

    /**
     * @throws SocialLoginException
     */
    public function assertCanLogin(?User $user, SocialProvider $provider): void
    {
        if ($user === null) {
            throw new SocialLoginException('account_not_found');
        }

        if ($user->role !== UserRole::Client) {
            Log::warning('social_login.not_client', ['user_id' => $user->id, 'provider' => $provider->value]);

            throw new SocialLoginException('invalid_credentials');
        }

        if ($user->status !== UserStatus::Active) {
            throw new SocialLoginException('user_inactive');
        }
    }

    /**
     * Correo del proveedor solo si el proveedor garantiza que pertenece al
     * usuario. Devuelve null en cualquier otro caso.
     */
    public function verifiedEmail(SocialProvider $provider, SocialiteUser $socialUser): ?string
    {
        return match ($provider) {
            SocialProvider::Google => $this->googleVerifiedEmail($socialUser),
            SocialProvider::Microsoft => $this->microsoftVerifiedEmail($socialUser),
        };
    }

    private function googleVerifiedEmail(SocialiteUser $socialUser): ?string
    {
        $raw = method_exists($socialUser, 'getRaw') ? $socialUser->getRaw() : [];
        $verified = $raw['email_verified'] ?? false;

        if (! $this->isTrue($verified)) {
            return null;
        }

        return $this->normalizeEmail($socialUser->getEmail());
    }

    /**
     * Microsoft no garantiza el correo de una cuenta de empresa: el
     * administrador de cualquier inquilino puede escribir uno ajeno. Por eso:
     * - Cuenta personal (inquilino de consumidores): el correo es válido.
     * - Cuenta de empresa: solo si el id_token trae `xms_edov` verdadero.
     */
    private function microsoftVerifiedEmail(SocialiteUser $socialUser): ?string
    {
        $claims = $this->idTokenClaims($socialUser);

        if ($claims === null) {
            return null;
        }

        $email = $this->normalizeEmail($claims['email'] ?? null);

        if ($email === null) {
            return null;
        }

        $isPersonalAccount = ($claims['tid'] ?? null) === self::MICROSOFT_CONSUMER_TENANT;

        if ($isPersonalAccount || $this->isTrue($claims['xms_edov'] ?? null)) {
            return $email;
        }

        return null;
    }

    /**
     * Notificaciones del id_token. No se valida la firma porque el token
     * llegó directo del endpoint de tokens de Microsoft, servidor a servidor
     * por TLS, en el canje del código (OpenID Connect Core, 3.1.3.7).
     *
     * @return array<string, mixed>|null
     */
    private function idTokenClaims(SocialiteUser $socialUser): ?array
    {
        $body = property_exists($socialUser, 'accessTokenResponseBody')
            ? (array) $socialUser->accessTokenResponseBody
            : [];

        $idToken = $body['id_token'] ?? null;

        if (! is_string($idToken)) {
            return null;
        }

        $parts = explode('.', $idToken);

        if (count($parts) !== 3) {
            return null;
        }

        $payload = base64_decode(strtr($parts[1], '-_', '+/'), true);
        $claims = $payload === false ? null : json_decode($payload, true);

        return is_array($claims) ? $claims : null;
    }

    /**
     * @throws SocialLoginException
     */
    private function findUserByEmail(string $email): User
    {
        $matches = User::query()
            ->whereRaw('LOWER(email) = ?', [$email])
            ->limit(2)
            ->get();

        // Cero o más de uno: no se adivina a qué cuenta entrar.
        if ($matches->count() !== 1) {
            throw new SocialLoginException('account_not_found');
        }

        return $matches->first();
    }

    private function normalizeEmail(mixed $email): ?string
    {
        if (! is_string($email) || trim($email) === '') {
            return null;
        }

        return mb_strtolower(trim($email));
    }

    private function isTrue(mixed $value): bool
    {
        return in_array($value, [true, 1, '1', 'true'], true);
    }

    /**
     * Lee y borra una entrada bajo un candado: dos peticiones simultáneas con
     * el mismo state o código no pueden recibir ambas el valor. Si el candado
     * está tomado, esta petición pierde (null).
     */
    private function pullOnce(string $key): mixed
    {
        $value = null;

        Cache::lock($key.':lock', self::LOCK_SECONDS)->get(function () use ($key, &$value): void {
            $value = Cache::pull($key);
        });

        return $value;
    }

    private function stateKey(string $state): string
    {
        return 'social-login:state:'.hash('sha256', $state);
    }

    private function codeKey(string $code): string
    {
        return 'social-login:code:'.hash('sha256', $code);
    }

    private function signupKey(string $ticket): string
    {
        return 'social-login:signup:'.hash('sha256', $ticket);
    }
}
