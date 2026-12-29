<?php

namespace App\Http\Controllers\Api;

use App\Enums\PaymentTypeKey;
use App\Exceptions\BillingException;
use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\Package;
use App\Models\Subscription;
use App\Services\Payments\PaymentService;
use App\Services\Subscriptions\BillingCalendar;
use App\Services\Subscriptions\OrderConfirmationService;
use App\Services\Subscriptions\PackagePurchaseService;
use App\Services\Subscriptions\StampBalanceService;
use App\Services\Subscriptions\SubscriptionService;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Contratación de paquetes y suscripción anual.
 *
 * GET   /api/billing/packages              catálogo
 * POST  /api/billing/checkout              {package: "basico"|"empresario"|"premium",
 *                                           payment_method?: PaymentTypeKey (solo paquetes)}
 * GET   /api/billing/me                    saldo y plan de la empresa; órdenes del usuario
 * POST  /api/billing/orders/{order}/confirm  al regresar de Mercado Pago: consulta el pago
 *                                           y lo aplica como el webhook; devuelve la orden
 * POST  /api/billing/orders/confirm-pending  igual, con las pendientes recientes del usuario
 * PATCH /api/billing/subscription/auto-renew  {enabled: bool}
 */
class BillingController extends Controller
{
    public function __construct(
        private readonly PackagePurchaseService $purchases,
        private readonly SubscriptionService $subscriptions,
        private readonly StampBalanceService $balance,
        private readonly BillingCalendar $calendar,
        private readonly PaymentService $payments,
        private readonly OrderConfirmationService $confirmations,
    ) {}

    public function packages(): JsonResponse
    {
        $packages = Package::query()
            ->with('packageType')
            ->where('is_active', true)
            // Registro de clientes: la prueba no se vende.
            ->where('is_trial', false)
            ->orderBy('price')
            ->get()
            ->map(fn (Package $package): array => [
                'code' => $package->code,
                'name' => $package->name,
                'type' => $package->packageType?->code,
                'stamps' => $package->stamps,
                'unlimited' => $package->isUnlimited(),
                'price' => (string) $package->price,
                'currency' => $package->currency,
                'plan' => $package->plan,
                'validity_months' => $package->validity_months,
                'auto_renew' => $package->isSubscription(),
            ]);

        return response()->json(['data' => $packages]);
    }

    public function checkout(Request $request): JsonResponse
    {
        $data = $request->validate([
            'package' => ['required', 'string', 'exists:packages,code'],
            // Opcional: limita Checkout Pro a un método registrado en config/payments.php.
            'payment_method' => [
                'bail',
                'nullable',
                'string',
                Rule::enum(PaymentTypeKey::class),
                function (string $attribute, mixed $value, Closure $fail): void {
                    if (! $this->payments->supports((string) $value)) {
                        $fail('El método de pago no está disponible.');
                    }
                },
            ],
        ]);

        $package = Package::query()->where('code', $data['package'])->firstOrFail();
        $method = isset($data['payment_method']) ? PaymentTypeKey::from($data['payment_method']) : null;

        // Premium se cobra con preapproval (solo tarjeta en Mercado Pago).
        if ($method !== null && $package->isSubscription()) {
            throw ValidationException::withMessages([
                'payment_method' => 'La suscripción se paga con tarjeta; no admite elegir método de pago.',
            ]);
        }

        try {
            $result = $this->purchases->checkout($request->user('api'), $package, $method);
        } catch (BillingException $e) {
            return $this->error($e);
        }

        return response()->json($result, 201);
    }

    public function me(Request $request): JsonResponse
    {
        $user = $request->user('api');
        $subscription = $this->subscriptions->currentFor($user);

        return response()->json([
            'balance' => $this->balance->summary($user),
            'subscription' => $subscription ? $this->subscriptionPayload($subscription) : null,
            'orders' => Order::query()
                ->with('package', 'payment.status')
                ->where('user_id', $user->id)
                ->latest('id')
                ->limit(20)
                ->get()
                ->map(fn (Order $order): array => $this->orderPayload($order)),
        ]);
    }

    /**
     * Regreso de Mercado Pago. Sólo el usuario que abrió la orden la puede
     * confirmar (otra orden responde 404, sin decir si existe). Una orden
     * ya pagada o fallida se devuelve sin consultar a Mercado Pago.
     */
    public function confirm(Request $request, int $order): JsonResponse
    {
        $user = $request->user('api');
        $model = Order::query()->with('package')->whereKey($order)->where('user_id', $user->id)->first();

        if ($model === null) {
            return $this->error(new BillingException('order_not_found'));
        }

        try {
            $model = $this->confirmations->confirm($model);
        } catch (BillingException $e) {
            return $this->error($e);
        }

        return response()->json(['order' => $this->orderPayload($model)]);
    }

    /**
     * Regreso de Mercado Pago sin external_reference: revisa las órdenes
     * pendientes del usuario de los últimos 7 días (máximo 10) y devuelve
     * las que se activaron.
     */
    public function confirmPending(Request $request): JsonResponse
    {
        try {
            $result = $this->confirmations->confirmPendingFor($request->user('api'));
        } catch (BillingException $e) {
            return $this->error($e);
        }

        return response()->json([
            'activated' => array_map(fn (Order $order): array => $this->orderPayload($order), $result['activated']),
            'checked' => $result['checked'],
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function orderPayload(Order $order): array
    {
        return [
            'id' => $order->id,
            'package' => $order->package?->name,
            'kind' => $order->kind->value,
            'status' => $order->status->value,
            // Último estado del pago en Mercado Pago (null si aún no hay pago):
            // `pending` con la orden pendiente es OXXO o SPEI por acreditarse.
            'payment_status' => $order->payment?->statusKey()?->value,
            'amount' => (string) $order->amount,
            'currency' => $order->currency,
            'paid_at' => $order->paid_at?->toIso8601String(),
            'created_at' => $order->created_at?->toIso8601String(),
        ];
    }

    public function autoRenew(Request $request): JsonResponse
    {
        $data = $request->validate([
            'enabled' => ['required', 'boolean'],
        ]);

        try {
            $subscription = $this->subscriptions->setAutoRenew($request->user('api'), (bool) $data['enabled']);
        } catch (BillingException $e) {
            return $this->error($e);
        }

        return response()->json(['subscription' => $this->subscriptionPayload($subscription)]);
    }

    /**
     * @return array<string, mixed>
     */
    private function subscriptionPayload(Subscription $subscription): array
    {
        $deadline = $subscription->end_date
            ? $this->calendar->autoRenewDeadline($subscription->end_date)
            : null;

        return [
            'id' => $subscription->id,
            'package' => $subscription->package?->name,
            'status' => $subscription->status?->code,
            'start_date' => $subscription->start_date?->toDateString(),
            'end_date' => $subscription->end_date?->toDateString(),
            'auto_renew' => $subscription->auto_renew,
            'auto_renew_can_be_disabled_until' => $deadline?->toDateString(),
        ];
    }

    private function error(BillingException $e): JsonResponse
    {
        return response()->json([
            'message' => $e->getMessage(),
            'code' => mb_strtoupper($e->reason),
        ], $e->status());
    }
}
