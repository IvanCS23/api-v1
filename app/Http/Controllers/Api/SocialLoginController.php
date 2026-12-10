<?php

namespace App\Http\Controllers\Api;

use App\Enums\AuditAction;
use App\Enums\SocialProvider;
use App\Exceptions\SocialLoginException;
use App\Exceptions\SocialSignupRequired;
use App\Http\Controllers\Controller;
use App\Http\Resources\UserResource;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\Auth\ApiTokenIssuer;
use App\Services\Auth\SocialLoginGrant;
use App\Services\Auth\SocialLoginService;
use App\Services\Auth\SocialSignupTicket;
use App\Services\Users\PasswordChangeSecurity;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\AbstractProvider;
use Throwable;

/**
 * Login social para usuarios Client que ya existen (FAC-9):
 *
 * 1. GET  /api/auth/{provider}/redirect?code_challenge=...  → guarda el
 *    challenge del navegador con el `state` y manda a Google/Microsoft.
 * 2. GET  /api/auth/{provider}/callback  → valida y redirige a
 *    FRONTEND_URL/auth/callback con ?code= (un solo uso, 60 s) o ?error=.
 * 3. POST /api/auth/social/exchange { code, code_verifier } → cambia el
 *    código por el token, con la misma respuesta que POST /api/login. Si
 *    el usuario tenía contraseña temporal, se descarta (ver
 *    discardTemporaryPassword).
 *
 * El destino de las redirecciones sale solo de config('app.frontend_url');
 * ningún parámetro de la petición lo puede cambiar.
 */
class SocialLoginController extends Controller
{
    /** base64url sin relleno de un SHA-256: 43 caracteres. */
    private const CODE_CHALLENGE_PATTERN = '/\A[A-Za-z0-9_-]{43}\z/';

    /** RFC 7636, sección 4.1. */
    private const CODE_VERIFIER_PATTERN = '/\A[A-Za-z0-9\-._~]{43,128}\z/';

    public function __construct(
        private readonly SocialLoginService $social,
        private readonly ApiTokenIssuer $tokens,
    ) {}

    public function redirect(Request $request, string $provider): RedirectResponse|JsonResponse
    {
        $provider = $this->provider($provider);
        $challenge = $request->query('code_challenge');

        if (! is_string($challenge) || preg_match(self::CODE_CHALLENGE_PATTERN, $challenge) !== 1) {
            return response()->json([
                'message' => 'La solicitud de inicio de sesión no es válida. Inténtalo de nuevo.',
                'code' => 'INVALID_CODE_CHALLENGE',
            ], 422);
        }

        if (! $provider->isConfigured()) {
            return $this->notConfigured($provider);
        }

        $state = $this->social->createState($provider, $challenge);

        return $this->driver($provider)->with(['state' => $state])->redirect();
    }

    public function callback(Request $request, string $provider): RedirectResponse
    {
        $provider = $this->provider($provider);

        if (! $provider->isConfigured()) {
            return $this->notConfigured($provider);
        }

        $challenge = $this->social->consumeState($provider, $request->query('state'));

        if ($challenge === null) {
            return $this->toFrontend(['error' => 'provider_error']);
        }

        // El usuario canceló o el proveedor falló: no se repite su texto.
        if ($request->has('error')) {
            return $this->toFrontend(['error' => 'provider_error']);
        }

        try {
            $socialUser = $this->driver($provider)->user();
        } catch (Throwable $e) {
            Log::warning('social_login.provider_error', [
                'provider' => $provider->value,
                'exception' => $e::class,
            ]);

            return $this->toFrontend(['error' => 'provider_error']);
        }

        try {
            $user = $this->social->resolveUser($provider, $socialUser);
        } catch (SocialSignupRequired $e) {
            // Registro de clientes: sin cuenta con ese correo verificado.
            return $this->toFrontend(['code' => $this->social->createSignupCode($e->profile, $challenge)]);
        } catch (SocialLoginException $e) {
            return $this->toFrontend(['error' => SocialLoginException::frontendCode($e->reason)]);
        }

        return $this->toFrontend(['code' => $this->social->createLoginCode($user, $provider, $challenge)]);
    }

    public function exchange(Request $request): JsonResponse
    {
        $data = $request->validate([
            'code' => ['required', 'string', 'max:128'],
            'code_verifier' => ['required', 'string', 'regex:'.self::CODE_VERIFIER_PATTERN],
        ]);

        try {
            $grant = $this->social->consumeLoginCode($data['code'], $data['code_verifier']);
        } catch (SocialLoginException $e) {
            return response()->json([
                'message' => $e->getMessage(),
                'code' => mb_strtoupper($e->reason),
            ], 422);
        }

        // Registro de clientes: el correo verificado no tiene cuenta. El
        // ticket vuelve en el cuerpo (nunca en la URL) con el correo y el
        // nombre para prellenar /registro/social.
        if ($grant instanceof SocialSignupTicket) {
            return response()->json([
                'status' => 'signup_required',
                'signup_token' => $grant->token,
                'email' => $grant->email,
                'name' => $grant->name,
            ]);
        }

        // Mismo emisor y misma respuesta que POST /api/login. El usuario se
        // bloquea para que la temporal y el token cambien juntos.
        [$user, $plainToken] = DB::transaction(function () use ($grant, $request): array {
            /** @var User $user */
            $user = User::query()->whereKey($grant->user->getKey())->lockForUpdate()->firstOrFail();

            if ($user->must_change_password === true) {
                $this->discardTemporaryPassword($user, $grant, $request);
            }

            return [$user, $this->tokens->issue($user, $request->ip())];
        });

        return response()->json([
            'token' => $plainToken,
            'user' => new UserResource($user->load('company')),
        ]);
    }

    /**
     * Un Client con contraseña temporal que entra por Google o Microsoft no
     * la necesita: su proveedor ya lo identificó. La temporal se reemplaza
     * por una al azar que nadie conoce (no se devuelve, registra ni envía) y
     * se borran sus enlaces de recuperación pendientes. Para volver a entrar
     * con contraseña usa "¿Olvidó su contraseña?".
     */
    private function discardTemporaryPassword(User $user, SocialLoginGrant $grant, Request $request): void
    {
        $user->forceFill([
            'password' => Hash::make(Str::password(64)),
            'must_change_password' => false,
            'password_changed_at' => now(),
        ])->save();

        PasswordChangeSecurity::forgetResetTokensFor($user->email);

        // Sin usuario autenticado en el canje: el actor es el propio usuario.
        AuditLogger::record($user, AuditAction::TemporaryPasswordDiscarded, $request, [
            'source' => 'social_login',
            'provider' => $grant->provider->value,
        ], $user);
    }

    private function provider(string $provider): SocialProvider
    {
        return SocialProvider::tryFrom($provider) ?? abort(404);
    }

    /**
     * Las rutas de API no tienen sesión: Socialite trabaja sin estado y el
     * `state` lo valida SocialLoginService.
     *
     * @return AbstractProvider
     */
    private function driver(SocialProvider $provider)
    {
        $driver = Socialite::driver($provider->value)->stateless();

        if ($provider === SocialProvider::Microsoft) {
            // openid + email: el id_token trae email, tid y xms_edov.
            $driver->scopes(['openid', 'profile', 'email']);
        }

        return $driver;
    }

    /**
     * @param  array{code: string}|array{error: string}  $params
     */
    private function toFrontend(array $params): RedirectResponse
    {
        $callbackUrl = rtrim((string) config('app.frontend_url'), '/').'/auth/callback';

        return redirect()->away($callbackUrl.'?'.http_build_query($params));
    }

    private function notConfigured(SocialProvider $provider): RedirectResponse
    {
        Log::warning('social_login.provider_not_configured', ['provider' => $provider->value]);

        return $this->toFrontend(['error' => 'provider_error']);
    }
}
