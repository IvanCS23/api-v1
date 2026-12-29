<?php

namespace App\Providers;

use App\Models\Bill;
use App\Models\Client;
use App\Models\Company;
use App\Models\Employe;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\OrderPayment;
use App\Models\Payment;
use App\Models\Product;
use App\Models\Quote;
use App\Models\QuoteItem;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\User;
use App\Policies\BillPolicy;
use App\Policies\ClientPolicy;
use App\Policies\CompanyPolicy;
use App\Policies\EmployePolicy;
use App\Policies\InvoiceItemPolicy;
use App\Policies\InvoicePolicy;
use App\Policies\OrderPaymentPolicy;
use App\Policies\PaymentPolicy;
use App\Policies\ProductPolicy;
use App\Policies\QuoteItemPolicy;
use App\Policies\QuotePolicy;
use App\Policies\SaleItemPolicy;
use App\Policies\SalePolicy;
use App\Policies\UserPolicy;
use App\Services\Library\ContractedPlansPaidPlanChecker;
use App\Services\Library\Contracts\PaidPlanChecker;
use App\Services\Library\LibraryAccess;
use App\Services\Security\PwnedPasswordVerifier;
use App\Support\Tenant\CurrentTenant;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\Response as AuthResponse;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Contracts\Validation\UncompromisedVerifier;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;
use SocialiteProviders\Manager\SocialiteWasCalled;
use SocialiteProviders\Microsoft\MicrosoftExtendSocialite;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(CurrentTenant::class);

        // Fase 6.32 (decisión B): uncompromised() espera 3 s y falla abierto con
        // un evento propio en el log. Es extend y no singleton porque el
        // proveedor de validación es diferido y registraría el suyo después.
        $this->app->extend(UncompromisedVerifier::class, fn ($verifier, $app) => new PwnedPasswordVerifier($app[HttpFactory::class]));

        // Biblioteca: el contenido de paga se abre con un plan comprado
        // vigente, según ContractedPlans (FAC-22).
        $this->app->bind(PaidPlanChecker::class, ContractedPlansPaidPlanChecker::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configureDefaults();
        $this->configurePolicies();
        $this->configureRateLimiting();

        // Sin este flag, cualquier API Resource devuelta directamente se
        // envuelve en {"data": ...}, lo que rompería el contrato JSON plano
        // que ya consume app-front (ver client.services.ts, que no
        // desenvuelve `.data` en create/update/show).
        JsonResource::withoutWrapping();

        // Login social: Socialite trae Google; Microsoft viene de
        // socialiteproviders y se registra con este evento (Laravel 11+).
        Event::listen(SocialiteWasCalled::class, [MicrosoftExtendSocialite::class, 'handle']);
    }

    /**
     * Registrar policies explícitamente (sin depender de auto-discovery).
     */
    protected function configurePolicies(): void
    {
        Gate::policy(Client::class, ClientPolicy::class);
        Gate::policy(Product::class, ProductPolicy::class);
        Gate::policy(Employe::class, EmployePolicy::class);
        Gate::policy(Sale::class, SalePolicy::class);
        Gate::policy(SaleItem::class, SaleItemPolicy::class);
        Gate::policy(Quote::class, QuotePolicy::class);
        Gate::policy(QuoteItem::class, QuoteItemPolicy::class);
        Gate::policy(Invoice::class, InvoicePolicy::class);
        Gate::policy(InvoiceItem::class, InvoiceItemPolicy::class);
        Gate::policy(Payment::class, PaymentPolicy::class);
        Gate::policy(OrderPayment::class, OrderPaymentPolicy::class);
        Gate::policy(Bill::class, BillPolicy::class);
        Gate::policy(User::class, UserPolicy::class);
        Gate::policy(Company::class, CompanyPolicy::class);

        // Biblioteca: escribir el contenido global (recursos, categorías y
        // tips) sólo el operador de la plataforma (users.is_platform_admin),
        // nunca el admin de una empresa.
        Gate::define('manage-library', fn (User $user): AuthResponse => $this->app->make(LibraryAccess::class)->canManage($user)
            ? AuthResponse::allow()
            : AuthResponse::deny('Sólo el operador de la plataforma puede editar la biblioteca.'));
    }

    /** Limita acciones PAC por usuario y factura, además del throttle API general. */
    protected function configureRateLimiting(): void
    {
        RateLimiter::for('pac-actions', function (Request $request): Limit {
            $actor = $request->user()?->getAuthIdentifier() ?? $request->ip();
            $invoice = (string) $request->route('invoice');

            return Limit::perMinute(10)->by($actor.'|'.$invoice);
        });

        // Fase 6.30: envío por correo. 3 por factura cada 10 min (evita reenvíos
        // en ráfaga al mismo cliente) y 20 por usuario por hora.
        RateLimiter::for('invoice-email', function (Request $request): array {
            $actor = $request->user()?->getAuthIdentifier() ?? $request->ip();

            return [
                Limit::perMinutes(10, 3)->by('invoice-email|invoice|'.$request->route('invoice')),
                Limit::perHour(20)->by('invoice-email|user|'.$actor),
            ];
        });

        // Fase 6.32: cambio de la propia contraseña. Comprueba la actual, así
        // que también frena intentos de adivinarla: por usuario y por IP.
        RateLimiter::for('my-password', function (Request $request): array {
            return [
                Limit::perMinutes(15, 5)->by('my-password|user|'.($request->user()?->getAuthIdentifier() ?? 'guest')),
                Limit::perMinutes(15, 20)->by('my-password|ip|'.$request->ip()),
            ];
        });

        // Fase 6.32 (D3): solicitar un enlace de recuperación. 5 por IP cada 15
        // minutos, 1 por correo por minuto y 5 por correo por hora. La clave
        // por correo vale exista o no la cuenta: el 429 no revela nada.
        RateLimiter::for('password-forgot', function (Request $request): array {
            $email = 'password-forgot|email|'.mb_strtolower(trim((string) $request->input('email')));
            $tooMany = fn () => response()->json(['message' => 'Demasiadas solicitudes. Espera un momento antes de intentar de nuevo.'], 429);

            return [
                Limit::perMinutes(15, 5)->by('password-forgot|ip|'.$request->ip())->response($tooMany),
                Limit::perMinute(1)->by($email.'|minute')->response($tooMany),
                Limit::perHour(5)->by($email.'|hour')->response($tooMany),
            ];
        });

        // Fase 6.32: usar un enlace. Los tokens son de 64 caracteres al azar;
        // el límite frena el ruido, no la fuerza bruta (inviable).
        RateLimiter::for('password-reset', function (Request $request): Limit {
            return Limit::perMinutes(15, 10)->by('password-reset|ip|'.$request->ip());
        });

        // FAC-9: redirect y callback del login social, sin sesión. Cada
        // redirect escribe un state en caché; un login completo usa dos.
        // Contador propio por IP (no se mezcla con /api/login).
        RateLimiter::for('social-login', function (Request $request): Limit {
            return Limit::perMinute(20)->by('social-login|ip|'.$request->ip());
        });

        // Registro de clientes: cada registro crea una empresa, un usuario y
        // un paquete de prueba. 5 por hora por IP, con correo o social.
        RateLimiter::for('registration', function (Request $request): Limit {
            return Limit::perHour(5)->by('registration|ip|'.$request->ip())
                ->response(fn () => response()->json(['message' => 'Demasiados registros desde esta red. Intenta de nuevo más tarde.'], 429));
        });

        // Registro de clientes: el enlace de verificación (sin sesión).
        RateLimiter::for('email-verify', function (Request $request): Limit {
            return Limit::perMinute(10)->by('email-verify|ip|'.$request->ip());
        });

        // Registro de clientes: reenviar el enlace, 1 por minuto y 5 por hora
        // por usuario.
        RateLimiter::for('email-verification-notification', function (Request $request): array {
            $key = 'email-verification|user|'.($request->user()?->getAuthIdentifier() ?? $request->ip());
            $tooMany = fn () => response()->json(['message' => 'Ya te enviamos un enlace. Espera un momento antes de pedir otro.'], 429);

            return [
                Limit::perMinute(1)->by($key.'|minute')->response($tooMany),
                Limit::perHour(5)->by($key.'|hour')->response($tooMany),
            ];
        });

        // Registro de clientes: reintentar el alta en Facturapi. Cada intento
        // puede llamar al PAC: 3 por hora por empresa.
        RateLimiter::for('pac-setup-retry', function (Request $request): Limit {
            return Limit::perHour(3)->by('pac-setup-retry|company|'.($request->user()?->company_id ?? $request->ip()))
                ->response(fn () => response()->json(['message' => 'Ya reintentaste varias veces. Espera un poco antes de volver a intentarlo.'], 429));
        });

        // Fase 6.27b: cada guardado de datos fiscales llama a Facturapi.
        RateLimiter::for('company-fiscal', function (Request $request): Limit {
            return Limit::perMinute(10)->by('company-fiscal|'.($request->user()?->getAuthIdentifier() ?? $request->ip()));
        });

        // Antes eran throttle:N,M sin nombre. Laravel les da a todos la misma
        // clave (el usuario o, sin sesión, la IP), así que compartían contador
        // con el general del grupo (throttle:120,1) y entre sí: el checkout
        // respondía 429 al primer clic si la pantalla ya había hecho 9
        // lecturas. Cada uno lleva ahora su propio contador, con la misma cuota.

        // Sin sesión, por IP: contraseña, canje del código del login social y
        // avisos de Mercado Pago.
        RateLimiter::for('login', function (Request $request): Limit {
            return Limit::perMinute(10)->by('login|ip|'.$request->ip());
        });

        RateLimiter::for('social-exchange', function (Request $request): Limit {
            return Limit::perMinute(10)->by('social-exchange|ip|'.$request->ip());
        });

        RateLimiter::for('mercadopago-webhook', function (Request $request): Limit {
            return Limit::perMinute(120)->by('mercadopago-webhook|ip|'.$request->ip());
        });

        // Con sesión, por usuario: cada checkout crea una orden y una
        // preferencia (o un preapproval) en Mercado Pago; activar la prueba
        // crea su paquete.
        RateLimiter::for('billing-checkout', function (Request $request): Limit {
            return Limit::perMinute(10)->by('billing-checkout|user|'.($request->user()?->getAuthIdentifier() ?? $request->ip()));
        });

        RateLimiter::for('billing-trial', function (Request $request): Limit {
            return Limit::perMinute(10)->by('billing-trial|user|'.($request->user()?->getAuthIdentifier() ?? $request->ip()));
        });

        // Confirmar al regresar de Mercado Pago: la página de éxito consulta
        // cada 3 s durante 60 s (21 veces); cada una puede llamar a Mercado Pago.
        RateLimiter::for('billing-confirm', function (Request $request): Limit {
            return Limit::perMinute(30)->by('billing-confirm|user|'.($request->user()?->getAuthIdentifier() ?? $request->ip()));
        });

        // Revisar las pendientes consulta hasta 10 órdenes en Mercado Pago.
        RateLimiter::for('billing-confirm-pending', function (Request $request): Limit {
            return Limit::perMinute(10)->by('billing-confirm-pending|user|'.($request->user()?->getAuthIdentifier() ?? $request->ip()));
        });

        // Fase 6.27b: frena intentos de adivinar la contraseña del CSD, por
        // empresa (aunque cambie el usuario) y por usuario.
        RateLimiter::for('company-csd', function (Request $request): array {
            $user = $request->user();

            return [
                Limit::perMinutes(10, 5)->by('company-csd|company|'.($user?->company_id ?? $request->ip())),
                Limit::perMinutes(10, 5)->by('company-csd|user|'.($user?->getAuthIdentifier() ?? $request->ip())),
            ];
        });
    }

    /**
     * Configure default behaviors for production-ready applications.
     */
    protected function configureDefaults(): void
    {
        Date::use(CarbonImmutable::class);

        DB::prohibitDestructiveCommands(
            app()->isProduction(),
        );

        Password::defaults(fn (): ?Password => app()->isProduction()
            ? Password::min(12)
                ->mixedCase()
                ->letters()
                ->numbers()
                ->symbols()
                ->uncompromised()
            : null,
        );
    }
}
