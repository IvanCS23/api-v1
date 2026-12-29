<?php

namespace App\Services\Subscriptions;

use App\Enums\OrderKind;
use App\Enums\OrderStatus;
use App\Enums\SubscriptionStatusCode;
use App\Exceptions\BillingException;
use App\Models\Order;
use App\Models\Subscription;
use App\Models\SubscriptionStatus;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Log;

/**
 * Órdenes pendientes que se resuelven consultando a Mercado Pago en lugar de
 * esperar el webhook (que en local no llega). Siempre con la lógica
 * idempotente del webhook (MercadoPagoWebhookService::confirmOrder()):
 *
 * - confirm():            una orden, al regresar de Mercado Pago.
 * - confirmPendingFor():  las pendientes recientes del usuario, cuando la
 *                         página de éxito no sabe qué orden se pagó.
 * - expireAbandoned():    billing:expire; cancela las pendientes viejas
 *                         después de una última consulta.
 */
class OrderConfirmationService
{
    public const PENDING_LOOKBACK_DAYS = 7;

    public const PENDING_LIMIT = 10;

    public const ABANDONED_AFTER_HOURS = 48;

    public function __construct(
        private readonly MercadoPagoClient $mercadoPago,
        private readonly MercadoPagoWebhookService $webhooks,
        private readonly SubscriptionService $subscriptions,
    ) {}

    /**
     * Una orden ya pagada o fallida se devuelve sin consultar.
     *
     * @throws BillingException
     */
    public function confirm(Order $order): Order
    {
        if ($order->status !== OrderStatus::Pending) {
            return $order;
        }

        $this->assertConfigured();

        if (! $this->check($order, 'confirm')) {
            throw new BillingException('payment_provider_error');
        }

        return $order->refresh()->load('package');
    }

    /**
     * Las más recientes primero. Si Mercado Pago falla con una se sigue con
     * las demás; si falla con todas, 503.
     *
     * @return array{activated: list<Order>, checked: int}
     *
     * @throws BillingException
     */
    public function confirmPendingFor(User $user): array
    {
        $this->assertConfigured();

        $orders = Order::query()
            ->with('package')
            ->where('user_id', $user->id)
            ->where('status', OrderStatus::Pending->value)
            ->whereIn('kind', [OrderKind::Package->value, OrderKind::Subscription->value])
            ->where('created_at', '>=', now()->subDays(self::PENDING_LOOKBACK_DAYS))
            ->latest('created_at')
            ->latest('id')
            ->limit(self::PENDING_LIMIT)
            ->get();

        $activated = [];
        $failures = 0;

        foreach ($orders as $order) {
            if (! $this->check($order, 'confirm_pending')) {
                $failures++;

                continue;
            }

            if ($order->refresh()->status === OrderStatus::Paid) {
                $activated[] = $order->load('package');
            }
        }

        if ($orders->isNotEmpty() && $failures === $orders->count()) {
            throw new BillingException('payment_provider_error');
        }

        return ['activated' => $activated, 'checked' => $orders->count()];
    }

    /**
     * Pendientes de más de 48 h: si en la última consulta resultan pagadas
     * se activan; si siguen pendientes se cancelan (Premium cancela también
     * su suscripción y su preapproval, como un checkout abandonado). Si no se
     * pudo consultar, se dejan para la siguiente corrida. Un pago que llegue
     * después por webhook se aplica como cualquier cobro tardío.
     *
     * @return array{cancelled: int, activated: int, unchecked: int}
     */
    public function expireAbandoned(): array
    {
        $result = ['cancelled' => 0, 'activated' => 0, 'unchecked' => 0];

        /** @var Collection<int, Order> $orders */
        $orders = Order::query()
            ->where('status', OrderStatus::Pending->value)
            ->whereIn('kind', [OrderKind::Package->value, OrderKind::Subscription->value])
            ->where('created_at', '<', now()->subHours(self::ABANDONED_AFTER_HOURS))
            ->orderBy('id')
            ->get();

        if ($orders->isEmpty()) {
            return $result;
        }

        if (! $this->mercadoPago->isConfigured()) {
            Log::warning('billing.abandoned_orders_unchecked', ['orders' => $orders->count(), 'reason' => 'payment_provider_unavailable']);
            $result['unchecked'] = $orders->count();

            return $result;
        }

        foreach ($orders as $order) {
            if (! $this->check($order, 'expire')) {
                $result['unchecked']++;

                continue;
            }

            $status = $order->refresh()->status;

            if ($status === OrderStatus::Paid) {
                $result['activated']++;
            } elseif ($status === OrderStatus::Pending && $this->cancel($order)) {
                $result['cancelled']++;
            }
        }

        return $result;
    }

    /**
     * true si Mercado Pago respondió (haya o no pago); false si falló.
     */
    private function check(Order $order, string $source): bool
    {
        try {
            $this->webhooks->confirmOrder($order);
        } catch (RequestException|ConnectionException $e) {
            Log::warning('billing.mercadopago_confirm_failed', [
                'order_id' => $order->id,
                'source' => $source,
                'exception' => $e::class,
                'provider_status' => $e instanceof RequestException ? $e->response->status() : null,
            ]);

            return false;
        }

        return true;
    }

    private function cancel(Order $order): bool
    {
        if ($order->kind === OrderKind::Subscription) {
            $subscription = Subscription::query()
                ->where('order_id', $order->id)
                ->where('subscription_status_id', SubscriptionStatus::idFor(SubscriptionStatusCode::Pending))
                ->first();

            if ($subscription !== null) {
                // También cancela la orden y, de mejor esfuerzo, el preapproval.
                $this->subscriptions->cancelPending($subscription);

                return $order->refresh()->status === OrderStatus::Cancelled;
            }
        }

        // Sólo si sigue pendiente: un webhook pudo pagarla mientras tanto.
        return Order::query()
            ->whereKey($order->id)
            ->where('status', OrderStatus::Pending->value)
            ->update(['status' => OrderStatus::Cancelled->value]) === 1;
    }

    /**
     * @throws BillingException
     */
    private function assertConfigured(): void
    {
        if (! $this->mercadoPago->isConfigured()) {
            throw new BillingException('payment_provider_unavailable');
        }
    }
}
