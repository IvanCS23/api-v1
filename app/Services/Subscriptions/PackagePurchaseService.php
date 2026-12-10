<?php

namespace App\Services\Subscriptions;

use App\Enums\OrderKind;
use App\Enums\OrderStatus;
use App\Enums\PaymentTypeKey;
use App\Enums\SubscriptionStatusCode;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Exceptions\BillingException;
use App\Models\Order;
use App\Models\Package;
use App\Models\Subscription;
use App\Models\SubscriptionStatus;
use App\Models\User;
use App\Services\Payments\PaymentService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Inicia la contratación. No activa nada: la activación ocurre cuando
 * Mercado Pago confirma el pago por webhook (MercadoPagoWebhookService).
 *
 * - Paquete (Básico, Empresario): pago único con Checkout Pro.
 * - Suscripción (Premium): preapproval con cobro cada 12 meses.
 */
class PackagePurchaseService
{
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
                'payer' => ['email' => $user->email],
                'external_reference' => "order:{$order->id}",
                'notification_url' => config('services.mercadopago.notification_url'),
                'back_urls' => [
                    'success' => config('services.mercadopago.back_url'),
                    'pending' => config('services.mercadopago.back_url'),
                    'failure' => config('services.mercadopago.back_url'),
                ],
                'auto_return' => 'approved',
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
        [$subscription, $order] = DB::transaction(function () use ($user, $package): array {
            $current = $this->subscriptions->currentFor($user, lock: true);

            if ($current?->hasStatus(SubscriptionStatusCode::Active)) {
                throw new BillingException('subscription_exists');
            }

            // Un checkout abandonado no debe bloquear uno nuevo.
            if ($current?->hasStatus(SubscriptionStatusCode::Pending)) {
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
                'payer_email' => $user->email,
                'back_url' => config('services.mercadopago.back_url'),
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
     * Pide a Mercado Pago cancelar los preapproval de las suscripciones
     * vencidas del usuario. Es de mejor esfuerzo: si falla, se registra y el
     * checkout continúa (el webhook tampoco activaría ese cobro tardío).
     */
    private function cancelExpiredPreapprovals(User $user): void
    {
        Subscription::query()
            ->where('user_id', $user->id)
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
     * @throws BillingException
     */
    private function failOrder(Order $order, Throwable $e): never
    {
        $order->update(['status' => OrderStatus::Failed]);

        Log::warning('billing.mercadopago_checkout_failed', [
            'order_id' => $order->id,
            'exception' => $e::class,
        ]);

        throw new BillingException('payment_provider_error');
    }
}
