<?php

namespace App\Services\Subscriptions;

use App\Enums\ClientPackageStatus;
use App\Enums\OrderKind;
use App\Enums\OrderStatus;
use App\Enums\SubscriptionStatusCode;
use App\Models\ClientPackage;
use App\Models\Order;
use App\Models\Subscription;
use App\Models\SubscriptionStatus;
use App\Services\Payments\Exceptions\InvalidMercadoPagoPayment;
use App\Services\Payments\Exceptions\UnsupportedPaymentMethod;
use App\Services\Payments\PaymentService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Procesa las notificaciones de Mercado Pago. Nunca confía en el cuerpo
 * del webhook: siempre vuelve a consultar el recurso en la API y valida
 * estado, monto y moneda. Es idempotente: el mismo pago no se aplica dos
 * veces (orders.mp_payment_id es único).
 *
 * Temas:
 * - payment                          → compra de paquete (Checkout Pro).
 * - subscription_authorized_payment  → cobro de la suscripción (primero y renovaciones).
 * - subscription_preapproval         → cambios de la suscripción en Mercado Pago.
 *
 * confirmOrder() aplica lo mismo al regresar de Mercado Pago
 * (POST /api/billing/orders/{order}/confirm): busca los pagos de la orden en
 * la API en lugar de esperar la notificación, que en local no llega.
 */
class MercadoPagoWebhookService
{
    private const CLOCK_SKEW_MINUTES = 5;

    public function __construct(
        private readonly MercadoPagoClient $mercadoPago,
        private readonly BillingCalendar $calendar,
        private readonly SubscriptionService $subscriptions,
        private readonly PaymentService $payments,
    ) {}

    public function handle(string $topic, string $resourceId): void
    {
        match ($topic) {
            'payment' => $this->handlePayment($resourceId),
            'subscription_authorized_payment' => $this->handleAuthorizedPayment($resourceId),
            'subscription_preapproval' => $this->handlePreapproval($resourceId),
            default => null,
        };
    }

    /**
     * Vuelve a procesar un pago ya hecho (billing:confirm-payment), con las
     * mismas validaciones del webhook. Devuelve qué pasó: `paid`,
     * `already_paid` o el motivo por el que no se aplicó.
     */
    public function reprocessPayment(string $paymentId): string
    {
        return $this->applyPayment($this->mercadoPago->getPayment($paymentId));
    }

    /**
     * Confirma una orden pendiente consultando a Mercado Pago. Nunca usa lo
     * que trae la URL de regreso; los errores de la API se propagan.
     */
    public function confirmOrder(Order $order): void
    {
        if ($order->status !== OrderStatus::Pending) {
            return;
        }

        match (true) {
            $order->kind === OrderKind::Package => $this->confirmPackage($order),
            $order->kind === OrderKind::Subscription && filled($order->mp_preapproval_id) => $this->confirmSubscription((string) $order->mp_preapproval_id),
            default => null,
        };
    }

    /**
     * Si hay un pago aprobado se aplica ése; si no, el más reciente (un
     * rechazo deja la orden fallida, uno pendiente no cambia nada).
     */
    private function confirmPackage(Order $order): void
    {
        $reference = "order:{$order->id}";
        $payments = array_values(array_filter(
            $this->mercadoPago->searchPayments($reference),
            fn (array $payment): bool => ($payment['external_reference'] ?? null) === $reference && $this->belongsToOrder($payment, $order),
        ));

        $approved = array_values(array_filter($payments, fn (array $payment): bool => ($payment['status'] ?? null) === 'approved'));
        $chosen = $approved[0] ?? $payments[0] ?? null;

        if ($chosen !== null) {
            $this->applyPayment($chosen);
        }
    }

    private function confirmSubscription(string $preapprovalId): void
    {
        foreach ($this->mercadoPago->searchAuthorizedPayments($preapprovalId) as $charge) {
            if (($charge['preapproval_id'] ?? null) === $preapprovalId) {
                $this->applyAuthorizedPayment($charge);
            }
        }
    }

    private function handlePayment(string $paymentId): void
    {
        $this->applyPayment($this->mercadoPago->getPayment($paymentId));
    }

    /**
     * @param  array<string, mixed>  $payment  datos de GET /v1/payments
     * @return string `paid`, `already_paid` o el motivo por el que no se aplicó
     */
    private function applyPayment(array $payment): string
    {
        $orderId = $this->orderIdFrom($payment['external_reference'] ?? null);

        // Pagos de suscripción llegan aquí también; se procesan por su propio tema.
        if ($orderId === null) {
            return 'no_order_reference';
        }

        return DB::transaction(function () use ($payment, $orderId): string {
            $order = Order::query()->with('package')->lockForUpdate()->find($orderId);

            if ($order === null || $order->kind !== OrderKind::Package) {
                return 'order_not_found';
            }

            // Un pago activa a lo más una orden: la de su external_reference
            // exacta, y sólo si ninguna otra orden lo tiene ya.
            $paymentId = isset($payment['id']) && is_scalar($payment['id']) ? (string) $payment['id'] : '';

            if ($order->status === OrderStatus::Paid) {
                return $order->mp_payment_id === $paymentId ? 'already_paid' : 'order_paid_with_another_payment';
            }

            if ($paymentId === '' || ($payment['external_reference'] ?? null) !== "order:{$order->id}") {
                return 'reference_mismatch';
            }

            if (! $this->belongsToOrder($payment, $order)) {
                Log::warning('billing.mercadopago_payment_not_of_order', ['order_id' => $order->id, 'mp_payment_id' => $paymentId]);

                return 'payment_not_of_order';
            }

            if ($this->usedByAnotherOrder($paymentId, $order)) {
                return 'payment_reused';
            }

            // Registra el pago (tabla payment) antes de decidir; si no se
            // puede registrar, la orden no se activa.
            $recorded = $this->recordPayment($payment, $order);

            $status = (string) ($payment['status'] ?? '');

            if (in_array($status, ['rejected', 'cancelled', 'refunded', 'charged_back'], true)) {
                $order->update(['status' => OrderStatus::Failed]);

                return 'payment_rejected';
            }

            if ($status !== 'approved') {
                return 'payment_pending'; // pending / in_process: se espera la siguiente notificación.
            }

            if (! $this->amountMatches($order, $payment['transaction_amount'] ?? null, $payment['currency_id'] ?? null)) {
                Log::warning('billing.mercadopago_amount_mismatch', ['order_id' => $order->id]);

                return 'amount_mismatch';
            }

            if (! $recorded) {
                return 'payment_not_recorded';
            }

            $order->update([
                'status' => OrderStatus::Paid,
                'mp_payment_id' => $paymentId,
                'paid_at' => now(),
            ]);

            $start = $this->calendar->today();

            ClientPackage::create([
                'user_id' => $order->user_id,
                'company_id' => $order->company_id,
                'package_id' => $order->package_id,
                'order_id' => $order->id,
                'status' => ClientPackageStatus::Active,
                'stamps_total' => (int) $order->package->stamps,
                // FAC-21: stamps_used ya no se escribe; lo consumido se cuenta en bills.
                'start_date' => $start->toDateString(),
                'end_date' => $this->calendar->periodEnd($start, $order->package->validity_months)->toDateString(),
            ]);

            return 'paid';
        });
    }

    /**
     * La external_reference sólo lleva el id de la orden, y ese id se puede
     * repetir si la tabla orders se vacía: Mercado Pago conserva los pagos
     * viejos con la misma referencia. Un pago hecho antes de crear la orden,
     * o cuya metadata es de otra empresa, no es de esta orden.
     *
     * @param  array<string, mixed>  $payment
     */
    private function belongsToOrder(array $payment, Order $order): bool
    {
        $companyId = is_array($payment['metadata'] ?? null) ? ($payment['metadata']['company_id'] ?? null) : null;

        if ($companyId !== null && (! is_scalar($companyId) || (string) $companyId !== (string) $order->company_id)) {
            return false;
        }

        $created = $payment['date_created'] ?? null;

        if (! is_string($created) || $created === '' || $order->created_at === null) {
            return true;
        }

        // Margen por diferencia de reloj entre este servidor y Mercado Pago.
        return CarbonImmutable::parse($created)->gte($order->created_at->toImmutable()->subMinutes(self::CLOCK_SKEW_MINUTES));
    }

    private function handleAuthorizedPayment(string $authorizedPaymentId): void
    {
        $this->applyAuthorizedPayment($this->mercadoPago->getAuthorizedPayment($authorizedPaymentId));
    }

    /**
     * @param  array<string, mixed>  $charge  datos de GET /authorized_payments
     */
    private function applyAuthorizedPayment(array $charge): void
    {
        $preapprovalId = $charge['preapproval_id'] ?? null;
        $payment = is_array($charge['payment'] ?? null) ? $charge['payment'] : [];
        $paymentId = isset($payment['id']) ? (string) $payment['id'] : null;

        if (! is_string($preapprovalId) || $paymentId === null || ($payment['status'] ?? null) !== 'approved') {
            return;
        }

        // authorized_payments solo trae {id, status} del pago: el detalle
        // (tipo, tarjeta, monto) se consulta en /v1/payments, fuera de la
        // transacción. Si falla, el controlador responde 500 y MP reintenta.
        $mpPayment = $this->mercadoPago->getPayment($paymentId);

        DB::transaction(function () use ($charge, $preapprovalId, $paymentId, $mpPayment): void {
            $subscription = Subscription::query()
                ->with('status', 'package')
                ->where('mp_preapproval_id', $preapprovalId)
                ->lockForUpdate()
                ->first();

            if ($subscription === null) {
                return;
            }

            // Reintento del mismo cobro: ya está en una orden de este
            // preapproval. En la orden de otro, se avisa y no se aplica.
            $existing = Order::query()->where('mp_payment_id', $paymentId)->lockForUpdate()->first();

            if ($existing !== null) {
                $sameSubscription = $existing->id === $subscription->order_id || $existing->mp_preapproval_id === $preapprovalId;

                if (! $sameSubscription) {
                    $this->logReusedPayment($paymentId, (int) $subscription->order_id, $existing);
                }

                return;
            }

            $package = $subscription->package;
            $previousStatus = (string) $subscription->status?->code;
            // Solo cancelPending() cancela: una suscripción cancelada nunca
            // se pagó (checkout abandonado o fallido). Si el usuario aun así
            // pagó su preapproval, ese cobro es su primer cobro.
            $isFirstCharge = in_array($previousStatus, [SubscriptionStatusCode::Pending->value, SubscriptionStatusCode::Cancelled->value], true);
            $order = $isFirstCharge ? Order::query()->find($subscription->order_id) : null;

            if ($order === null) {
                $order = new Order([
                    'user_id' => $subscription->user_id,
                    'company_id' => $subscription->company_id,
                    'package_id' => $subscription->package_id,
                    'kind' => OrderKind::SubscriptionRenewal,
                    'amount' => $package->price,
                    'currency' => $package->currency,
                    'mp_preapproval_id' => $preapprovalId,
                ]);
            }

            if (! $this->amountMatches($order, $charge['transaction_amount'] ?? null, $charge['currency_id'] ?? null)) {
                Log::warning('billing.mercadopago_amount_mismatch', ['subscription_id' => $subscription->id]);

                return;
            }

            if (! $this->recordPayment($mpPayment, $order)) {
                return;
            }

            $order->fill([
                'status' => OrderStatus::Paid,
                'mp_payment_id' => $paymentId,
                'paid_at' => now(),
            ])->save();

            $this->activateOrRefund($subscription, $order, $preapprovalId, $previousStatus, $isFirstCharge);
        });
    }

    /**
     * Único punto que activa una suscripción por un cobro, sea primer cobro
     * (pending o cancelled), cobro tardío (expired) o renovación (active).
     *
     * Regla: una empresa tiene a lo más una suscripción activa, la haya
     * contratado el client que sea. Si ya tiene OTRA activa, el cobro queda
     * registrado en su orden (el mp_payment_id evita aplicarlo dos veces)
     * pero no se activa; se devuelve a mano. La renovación de la misma
     * suscripción activa no pasa por esa revisión.
     */
    private function activateOrRefund(Subscription $subscription, Order $order, string $preapprovalId, string $previousStatus, bool $isFirstCharge): void
    {
        $renewsItself = $previousStatus === SubscriptionStatusCode::Active->value;
        $activeElsewhere = $renewsItself ? null : $this->otherActiveSubscription($subscription);

        if ($activeElsewhere !== null) {
            $this->refundDuplicateCharge($subscription, $activeElsewhere, $order, $preapprovalId, $previousStatus);

            return;
        }

        $wasCancelled = $previousStatus === SubscriptionStatusCode::Cancelled->value;

        // Renovación de una suscripción vigente: el nuevo año empieza al
        // terminar el anterior. Primer cobro o suscripción ya vencida:
        // empieza hoy.
        $continues = $renewsItself && $subscription->end_date !== null;
        $start = $continues ? $subscription->end_date->toImmutable()->addDay() : $this->calendar->today();

        $subscription->update([
            'subscription_status_id' => SubscriptionStatus::idFor(SubscriptionStatusCode::Active),
            'order_id' => $isFirstCharge ? $order->id : $subscription->order_id,
            'start_date' => $continues ? $subscription->start_date : $start->toDateString(),
            'end_date' => $this->calendar->periodEnd($start, $subscription->package->validity_months)->toDateString(),
            // cancelPending() la dejó sin autorrenovación; si Mercado Pago
            // cobró, el preapproval sigue autorizado y renovará.
            ...($wasCancelled ? ['auto_renew' => true, 'auto_renew_changed_at' => now()] : []),
        ]);

        // La que se reactivó reemplaza al checkout que la había sustituido.
        if ($wasCancelled) {
            $this->cancelOtherPending($subscription);
        }
    }

    private function otherActiveSubscription(Subscription $subscription): ?Subscription
    {
        return Subscription::query()
            ->where('company_id', $subscription->company_id)
            ->whereKeyNot($subscription->getKey())
            ->where('subscription_status_id', SubscriptionStatus::idFor(SubscriptionStatusCode::Active))
            ->lockForUpdate()
            ->first();
    }

    private function cancelOtherPending(Subscription $subscription): void
    {
        Subscription::query()
            ->where('company_id', $subscription->company_id)
            ->whereKeyNot($subscription->getKey())
            ->where('subscription_status_id', SubscriptionStatus::idFor(SubscriptionStatusCode::Pending))
            ->lockForUpdate()
            ->get()
            ->each(fn (Subscription $pending) => $this->subscriptions->cancelPending($pending));
    }

    /**
     * Cobro de una suscripción cuando la empresa ya tiene otra activa: si
     * estaba pendiente pasa a cancelada, se pide a Mercado Pago que cancele
     * ese preapproval (mejor esfuerzo) y se avisa en el log para reembolsar a
     * mano: billing.payment_on_duplicate_subscription, con el estado previo
     * (pending, cancelled o expired) en previous_status.
     */
    private function refundDuplicateCharge(Subscription $charged, Subscription $active, Order $order, string $preapprovalId, string $previousStatus): void
    {
        if ($previousStatus === SubscriptionStatusCode::Pending->value) {
            // Sin aviso a Mercado Pago aquí: la cancelación se pide abajo.
            $this->subscriptions->cancelPending($charged, notifyProvider: false);
        }

        try {
            $this->mercadoPago->updatePreapprovalStatus($preapprovalId, 'cancelled');
        } catch (Throwable $e) {
            Log::info('billing.mercadopago_cancel_pending_failed', [
                'subscription_id' => $charged->id,
                'exception' => $e::class,
            ]);
        }

        Log::warning('billing.payment_on_duplicate_subscription', [
            'user_id' => $charged->user_id,
            'company_id' => $charged->company_id,
            'subscription_id' => $charged->id,
            'active_subscription_id' => $active->id,
            'order_id' => $order->id,
            'mp_payment_id' => $order->mp_payment_id,
            'mp_preapproval_id' => $preapprovalId,
            'previous_status' => $previousStatus,
        ]);
    }

    /**
     * Si el usuario pausa o cancela desde su cuenta de Mercado Pago, la
     * autorrenovación queda desactivada aquí también.
     */
    private function handlePreapproval(string $preapprovalId): void
    {
        $preapproval = $this->mercadoPago->getPreapproval($preapprovalId);
        $status = (string) ($preapproval['status'] ?? '');

        if (! in_array($status, ['paused', 'cancelled'], true)) {
            return;
        }

        Subscription::query()
            ->where('mp_preapproval_id', $preapprovalId)
            ->where('auto_renew', true)
            ->update(['auto_renew' => false, 'auto_renew_changed_at' => now()]);
    }

    /**
     * Registra el pago de Mercado Pago (datos de GET /v1/payments) y lo liga a
     * la orden. Un método no soportado o un pago mal formado no es
     * reintentable: se avisa en el log y la orden no se activa (el webhook
     * responde 200, igual que con un monto que no coincide).
     *
     * @param  array<string, mixed>  $mpPayment
     */
    private function recordPayment(array $mpPayment, Order $order): bool
    {
        try {
            $this->payments->recordMercadoPagoPayment($mpPayment, $order);
        } catch (UnsupportedPaymentMethod|InvalidMercadoPagoPayment $e) {
            Log::warning('billing.mercadopago_payment_not_recorded', [
                'order_id' => $order->id,
                'mp_payment_id' => $mpPayment['id'] ?? null,
                'payment_type_id' => $mpPayment['payment_type_id'] ?? null,
                'exception' => $e::class,
                'message' => $e->getMessage(),
            ]);

            return false;
        }

        return true;
    }

    /**
     * El pago ya activó otra orden: no se aplica de nuevo (el índice único
     * de orders.mp_payment_id lo impediría con un 500 y Mercado Pago
     * reintentaría sin fin). Se avisa para revisarlo a mano.
     */
    private function usedByAnotherOrder(string $paymentId, Order $order): bool
    {
        $existing = Order::query()
            ->where('mp_payment_id', $paymentId)
            ->whereKeyNot($order->id)
            ->lockForUpdate()
            ->first();

        if ($existing === null) {
            return false;
        }

        $this->logReusedPayment($paymentId, $order->id, $existing);

        return true;
    }

    private function logReusedPayment(string $paymentId, int $orderId, Order $existing): void
    {
        Log::warning('billing.mercadopago_payment_reused', [
            'mp_payment_id' => $paymentId,
            'order_id' => $orderId,
            'existing_order_id' => $existing->id,
        ]);
    }

    private function orderIdFrom(mixed $externalReference): ?int
    {
        if (! is_string($externalReference) || ! preg_match('/^order:(\d+)$/', $externalReference, $m)) {
            return null;
        }

        return (int) $m[1];
    }

    private function amountMatches(Order $order, mixed $amount, mixed $currency): bool
    {
        if (! is_numeric($amount)) {
            return false;
        }

        // Comparación en centavos: evita errores de punto flotante sin depender de bcmath.
        $sameAmount = (int) round((float) $amount * 100) === (int) round((float) $order->amount * 100);
        // Sin moneda no se puede comparar: no se activa.
        $sameCurrency = is_string($currency) && strtoupper($currency) === strtoupper($order->currency);

        return $sameAmount && $sameCurrency;
    }
}
