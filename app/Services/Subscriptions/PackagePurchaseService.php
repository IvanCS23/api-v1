<?php

namespace App\Services\Subscriptions;

use App\Enums\OrderKind;
use App\Enums\OrderStatus;
use App\Enums\PaymentTypeKey;
use App\Enums\SubscriptionStatusCode;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Exceptions\BillingException;
use App\Models\Company;
use App\Models\Order;
use App\Models\Package;
use App\Models\Subscription;
use App\Models\SubscriptionStatus;
use App\Models\User;
use App\Services\Payments\PaymentService;
use App\Support\Subscriptions\MercadoPagoBackUrl;
use App\Support\Subscriptions\MercadoPagoTestPayer;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Inicia la contratación. No activa nada: la activación ocurre cuando
 * Mercado Pago confirma el pago, por webhook o al regresar a la página de
 * éxito (MercadoPagoWebhookService::confirmOrder()).
 *
 * - Paquete (Básico, Empresario): pago único con Checkout Pro.
 * - Suscripción (Premium): preapproval con cobro cada 12 meses. A lo más
 *   una por empresa, la contrate el client que sea.
 */
class PackagePurchaseService
{
    /**
     * Un checkout de Premium pendiente de otro client de la empresa bloquea
     * uno nuevo durante este tiempo; después se da por abandonado y se
     * reemplaza. Si aun así se paga, el webhook lo trata como cobro duplicado.
     */
    public const PENDING_CHECKOUT_HOURS = 24;

    public function __construct(
        private readonly MercadoPagoClient $mercadoPago,
        private readonly SubscriptionService $subscriptions,
        private readonly PaymentService $payments,
    ) {}

    /**
     * $method solo aplica a paquetes (Checkout Pro): limita el checkout a ese
     * método. Sin él se ofrecen todos los registrados en config/payments.php.
     * La suscripción (preapproval) no lo usa.
     *
     * @return array{order_id: int, checkout_url: string}
     *
     * @throws BillingException
     */
    public function checkout(User $user, Package $package, ?PaymentTypeKey $method = null): array
    {
        $this->assertCanPurchase($user, $package);

        $package->loadMissing('packageType');

        return $package->isSubscription()
            ? $this->startSubscription($user, $package)
            : $this->startPackage($user, $package, $method);
    }

    /**
     * @return array{order_id: int, checkout_url: string}
     */
    private function startPackage(User $user, Package $package, ?PaymentTypeKey $method): array
    {
        $order = Order::create([
            'user_id' => $user->id,
            'company_id' => $user->company_id,
            'package_id' => $package->id,
            'kind' => OrderKind::Package,
            'status' => OrderStatus::Pending,
            'amount' => $package->price,
            'currency' => $package->currency,
        ]);

        try {
            $preference = $this->mercadoPago->createPreference($this->payments->configureCheckout([
                'items' => [[
                    'id' => $package->code,
                    'title' => "FacturaPro - Paquete {$package->name} ({$package->stamps} timbres)",
                    'quantity' => 1,
                    'unit_price' => (float) $package->price,
                    'currency_id' => $package->currency,
                ]],
                ...$this->preferencePayer($user),
                'external_reference' => "order:{$order->id}",
                // Vuelve en el pago: se compara con la empresa de la orden.
                'metadata' => ['order_id' => $order->id, 'company_id' => $order->company_id],
                ...$this->notificationUrl(),
                'back_urls' => [
                    'success' => config('services.mercadopago.back_url'),
                    'pending' => config('services.mercadopago.back_url'),
                    'failure' => config('services.mercadopago.back_url'),
                ],
                ...$this->autoReturn(),
            ], $method), "order-{$order->id}");
        } catch (Throwable $e) {
            $this->failOrder($order, $e);
        }

        $order->update(['mp_preference_id' => $preference['id'] ?? null]);

        return ['order_id' => $order->id, 'checkout_url' => $this->checkoutUrl($preference)];
    }

    /**
     * @return array{order_id: int, checkout_url: string}
     */
    private function startSubscription(User $user, Package $package): array
    {
        // Antes de crear la orden: con estos datos Mercado Pago rechaza el
        // preapproval y sólo quedaría una orden fallida.
        $backUrl = $this->subscriptionBackUrl();
        $payerEmail = $this->preapprovalPayerEmail($user);

        [$subscription, $order] = DB::transaction(function () use ($user, $package): array {
            // Dos clients de la empresa a la vez: la fila de la empresa
            // ordena sus checkouts (aunque todavía no haya suscripciones).
            Company::query()->whereKey($user->company_id)->lockForUpdate()->first();

            $current = $this->subscriptions->currentFor($user, lock: true);

            if ($current?->hasStatus(SubscriptionStatusCode::Active)) {
                throw new BillingException('subscription_exists');
            }

            if ($current?->hasStatus(SubscriptionStatusCode::Pending)) {
                // El checkout reciente de otro client sigue en curso.
                if ($current->user_id !== $user->id && ! $this->isAbandoned($current)) {
                    throw new BillingException('subscription_pending');
                }

                // Uno abandonado (propio o viejo) no debe bloquear uno nuevo.
                $this->subscriptions->cancelPending($current);
            }

            // Una suscripción vencida puede conservar su preapproval autorizado
            // y cobrar tarde, ya con la nueva activa.
            $this->cancelExpiredPreapprovals($user);

            $subscription = Subscription::create([
                'user_id' => $user->id,
                'company_id' => $user->company_id,
                'package_id' => $package->id,
                'subscription_status_id' => SubscriptionStatus::idFor(SubscriptionStatusCode::Pending),
                'auto_renew' => true,
            ]);

            $order = Order::create([
                'user_id' => $user->id,
                'company_id' => $user->company_id,
                'package_id' => $package->id,
                'kind' => OrderKind::Subscription,
                'status' => OrderStatus::Pending,
                'amount' => $package->price,
                'currency' => $package->currency,
            ]);

            $subscription->update(['order_id' => $order->id]);

            return [$subscription, $order];
        });

        try {
            $preapproval = $this->mercadoPago->createPreapproval([
                'reason' => "FacturaPro - {$package->name} (anual, timbres ilimitados)",
                'external_reference' => "sub:{$subscription->id}",
                'payer_email' => $payerEmail,
                'back_url' => $backUrl,
                'auto_recurring' => [
                    'frequency' => $package->validity_months,
                    'frequency_type' => 'months',
                    'transaction_amount' => (float) $package->price,
                    'currency_id' => $package->currency,
                ],
                'status' => 'pending',
            ], "subscription-{$subscription->id}");
        } catch (Throwable $e) {
            $this->subscriptions->cancelPending($subscription, notifyProvider: false);
            $this->failOrder($order, $e);
        }

        $subscription->update(['mp_preapproval_id' => $preapproval['id'] ?? null]);
        $order->update(['mp_preapproval_id' => $preapproval['id'] ?? null]);

        return ['order_id' => $order->id, 'checkout_url' => (string) ($preapproval['init_point'] ?? '')];
    }

    /**
     * Regreso automático a back_urls.success tras un pago aprobado. Mercado
     * Pago lo rechaza (400 invalid_auto_return) si la URL no es pública, como
     * http://localhost en desarrollo; ahí se omite y Mercado Pago muestra un
     * botón para volver al sitio.
     *
     * @return array<string, string>
     */
    private function autoReturn(): array
    {
        $backUrl = config('services.mercadopago.back_url');

        return MercadoPagoBackUrl::subscriptionProblem(is_string($backUrl) ? $backUrl : null) === null
            ? ['auto_return' => 'approved']
            : [];
    }

    /**
     * Sin URL Mercado Pago no avisa del pago: se activa al regresar o al
     * abrir los planes (confirm-pending). Se registra para notarlo.
     *
     * @return array{notification_url?: string}
     */
    private function notificationUrl(): array
    {
        $url = config('services.mercadopago.notification_url');

        if (blank($url)) {
            Log::warning('billing.mercadopago_notification_url_missing', [
                'hint' => 'Define MERCADOPAGO_NOTIFICATION_URL (https pública) para recibir el webhook.',
            ]);

            return [];
        }

        return ['notification_url' => (string) $url];
    }

    /**
     * Pagador de Checkout Pro: el usuario, o el comprador de prueba en local
     * y testing (sin él no se manda y el comprador lo escribe en Mercado Pago).
     *
     * @return array{payer?: array{email: string}}
     */
    private function preferencePayer(User $user): array
    {
        $email = MercadoPagoTestPayer::payerEmailFor($user, (string) app()->environment());

        return $email === null ? [] : ['payer' => ['email' => $email]];
    }

    /**
     * El preapproval exige payer_email: en local y testing sin comprador de
     * prueba no se puede contratar Premium.
     *
     * @throws BillingException
     */
    private function preapprovalPayerEmail(User $user): string
    {
        $email = MercadoPagoTestPayer::payerEmailFor($user, (string) app()->environment());

        if ($email === null) {
            Log::warning('billing.mercadopago_test_payer_missing', [
                'environment' => (string) app()->environment(),
                'hint' => 'Define MERCADOPAGO_TEST_PAYER_EMAIL con el correo del comprador de prueba del sandbox.',
            ]);

            throw new BillingException('test_payer_missing');
        }

        return $email;
    }

    /**
     * @throws BillingException
     */
    private function subscriptionBackUrl(): string
    {
        $backUrl = config('services.mercadopago.back_url');
        $problem = MercadoPagoBackUrl::subscriptionProblem(is_string($backUrl) ? $backUrl : null);

        if ($problem !== null) {
            // La URL de regreso no es secreta: se registra para corregirla.
            Log::warning('billing.mercadopago_back_url_invalid', [
                'back_url' => is_string($backUrl) ? $backUrl : null,
                'reason' => $problem,
                'hint' => 'MERCADOPAGO_BACK_URL debe ser una URL https pública para la suscripción anual.',
            ]);

            throw new BillingException('back_url_invalid');
        }

        return trim((string) $backUrl);
    }

    private function isAbandoned(Subscription $pending): bool
    {
        return $pending->created_at !== null
            && $pending->created_at->lt(now()->subHours(self::PENDING_CHECKOUT_HOURS));
    }

    /**
     * Pide a Mercado Pago cancelar los preapproval de las suscripciones
     * vencidas de la empresa. Es de mejor esfuerzo: si falla, se registra y el
     * checkout continúa (el webhook tampoco activaría ese cobro tardío).
     */
    private function cancelExpiredPreapprovals(User $user): void
    {
        Subscription::query()
            ->where('company_id', $user->company_id)
            ->where('subscription_status_id', SubscriptionStatus::idFor(SubscriptionStatusCode::Expired))
            ->whereNotNull('mp_preapproval_id')
            ->get()
            ->each(function (Subscription $expired): void {
                try {
                    $this->mercadoPago->updatePreapprovalStatus($expired->mp_preapproval_id, 'cancelled');
                } catch (Throwable $e) {
                    Log::warning('billing.mercadopago_cancel_expired_failed', [
                        'subscription_id' => $expired->id,
                        'mp_preapproval_id' => $expired->mp_preapproval_id,
                        'exception' => $e::class,
                    ]);
                }
            });
    }

    /**
     * @throws BillingException
     */
    private function assertCanPurchase(User $user, Package $package): void
    {
        if ($user->role !== UserRole::Client) {
            throw new BillingException('role_not_allowed');
        }

        if ($user->status !== UserStatus::Active) {
            throw new BillingException('account_inactive');
        }

        // Registro de clientes: el paquete de prueba no se compra.
        if (! $package->is_active || $package->is_trial) {
            throw new BillingException('package_not_available');
        }

        if (! $this->mercadoPago->isConfigured()) {
            throw new BillingException('payment_provider_unavailable');
        }
    }

    /**
     * En sandbox Mercado Pago da una URL distinta para Checkout Pro.
     *
     * @param  array<string, mixed>  $preference
     */
    private function checkoutUrl(array $preference): string
    {
        $key = config('services.mercadopago.sandbox') ? 'sandbox_init_point' : 'init_point';

        return (string) ($preference[$key] ?? $preference['init_point'] ?? '');
    }

    /**
     * Qué respondió Mercado Pago cuando rechaza la petición: código HTTP,
     * error, mensaje y causas. Sólo el cuerpo de la respuesta, que no trae
     * el access token (va en el encabezado de la petición, no se registra).
     *
     * @return array<string, mixed>
     */
    private function providerError(Throwable $e): array
    {
        if (! $e instanceof RequestException) {
            return [];
        }

        $body = $e->response->json();
        $body = is_array($body) ? $body : [];
        $causes = is_array($body['cause'] ?? null) ? $body['cause'] : [];

        return [
            'provider_status' => $e->response->status(),
            'provider_error' => is_string($body['error'] ?? null) ? $body['error'] : null,
            'provider_message' => is_string($body['message'] ?? null) ? $body['message'] : null,
            'provider_causes' => array_values(array_filter(array_map(
                fn (mixed $cause): ?string => is_array($cause) && is_string($cause['description'] ?? null) ? $cause['description'] : null,
                $causes,
            ))),
        ];
    }

    /**
     * @throws BillingException
     */
    private function failOrder(Order $order, Throwable $e): never
    {
        $order->update(['status' => OrderStatus::Failed]);

        Log::warning('billing.mercadopago_checkout_failed', [
            'order_id' => $order->id,
            'exception' => $e::class,
            ...$this->providerError($e),
        ]);

        throw new BillingException('payment_provider_error');
    }
}
