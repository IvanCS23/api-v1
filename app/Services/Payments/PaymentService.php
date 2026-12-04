<?php

namespace App\Services\Payments;

use App\Enums\PaymentStatusKey;
use App\Enums\PaymentTypeKey;
use App\Models\Order;
use App\Models\OrderPayment;
use App\Models\PaymentStatus;
use App\Models\PaymentType;
use App\Services\Payments\Contracts\PaymentMethodFactory;
use App\Services\Payments\Exceptions\InvalidMercadoPagoPayment;
use App\Services\Payments\Exceptions\UnsupportedPaymentMethod;
use Carbon\CarbonImmutable;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

/**
 * Contexto del Abstract Factory. Mantiene el registro de métodos de pago
 * (una fábrica por tipo) y es el único punto que:
 *  - decide qué métodos se ofrecen en el checkout de Mercado Pago, y
 *  - registra en la tabla payment cada pago confirmado por Mercado Pago.
 */
class PaymentService
{
    /**
     * Tipos de Mercado Pago que se tratan con la fábrica de otro tipo.
     */
    protected const ALIASES = [
        'prepaid_card' => PaymentTypeKey::DebitCard,
    ];

    /**
     * Campos de la respuesta de MP que se guardan en payment.response.
     * Se excluyen a propósito card, payer y datos personales.
     */
    protected const RESPONSE_FIELDS = [
        'id', 'status', 'status_detail', 'payment_type_id', 'payment_method_id',
        'transaction_amount', 'currency_id', 'installments', 'external_reference',
        'date_created', 'date_approved', 'date_last_updated', 'date_of_expiration',
        'live_mode', 'operation_type',
    ];

    /** @var array<string, PaymentMethodFactory> */
    protected array $factories = [];

    /**
     * @param  iterable<PaymentMethodFactory>  $factories
     */
    public function __construct(iterable $factories = [])
    {
        foreach ($factories as $factory) {
            $this->register($factory);
        }
    }

    public function register(PaymentMethodFactory $factory): static
    {
        $this->factories[$factory->key()->value] = $factory;

        return $this;
    }

    public function supports(PaymentTypeKey|string $type): bool
    {
        return $this->normalize($type) !== null;
    }

    public function factoryFor(PaymentTypeKey|string $type): PaymentMethodFactory
    {
        $key = $this->normalize($type);

        if ($key === null) {
            throw UnsupportedPaymentMethod::for($type instanceof PaymentTypeKey ? $type->value : $type);
        }

        return $this->factories[$key->value];
    }

    /**
     * Métodos disponibles para mostrar en el frontend.
     *
     * @return list<array{type: string, label: string}>
     */
    public function availableMethods(): array
    {
        return array_values(array_map(
            fn (PaymentMethodFactory $f) => ['type' => $f->key()->value, 'label' => $f->key()->label()],
            $this->factories,
        ));
    }

    /**
     * Ajusta una preferencia de Checkout Pro.
     * Con $method: solo ese método. Sin $method: todos los registrados (excluye el resto).
     *
     * @param  array<string, mixed>  $preference
     * @return array<string, mixed>
     */
    public function configureCheckout(array $preference, PaymentTypeKey|string|null $method = null): array
    {
        if ($method !== null) {
            return $this->factoryFor($method)->createCheckoutConfigurator()->configure($preference);
        }

        $excluded = array_values(array_filter(
            PaymentTypeKey::mercadoPagoTypes(),
            fn (string $type) => ! isset($this->factories[$type]),
        ));

        if ($excluded !== []) {
            $preference['payment_methods'] = array_merge($preference['payment_methods'] ?? [], [
                'excluded_payment_types' => array_map(fn (string $id) => ['id' => $id], $excluded),
            ]);
        }

        return $preference;
    }

    /**
     * Registra (o actualiza) el pago a partir de la respuesta de GET /v1/payments/{id}
     * y lo liga a las órdenes que cubre. Idempotente por mp_payment_id.
     *
     * Debe llamarse con datos obtenidos de la API de MP (nunca del body del webhook).
     *
     * @param  array<string, mixed>  $mpPayment
     */
    public function recordMercadoPagoPayment(array $mpPayment, Order ...$orders): OrderPayment
    {
        $mpId = Arr::get($mpPayment, 'id');
        $amount = Arr::get($mpPayment, 'transaction_amount');
        $type = Arr::get($mpPayment, 'payment_type_id');

        if (! is_scalar($mpId) || (string) $mpId === '') {
            throw new InvalidMercadoPagoPayment('El pago de Mercado Pago no trae id.');
        }
        if (! is_numeric($amount) || $amount < 0) {
            throw new InvalidMercadoPagoPayment("Monto inválido en el pago {$mpId}.");
        }
        if (! is_string($type)) {
            throw new InvalidMercadoPagoPayment("El pago {$mpId} no trae payment_type_id.");
        }

        $factory = $this->factoryFor($type);
        $details = $factory->createDetailsExtractor()->extract($mpPayment);
        $incoming = PaymentStatusKey::fromMercadoPago(Arr::get($mpPayment, 'status'));
        [$subtotal, $iva, $total] = $this->breakdown((float) $amount);

        return DB::transaction(function () use ($mpId, $mpPayment, $factory, $details, $incoming, $subtotal, $iva, $total, $orders) {
            $payment = OrderPayment::query()->where('mp_payment_id', (string) $mpId)->lockForUpdate()->first()
                ?? new OrderPayment(['mp_payment_id' => (string) $mpId]);

            // Notificaciones fuera de orden: un estado final no regresa a uno intermedio.
            $current = $payment->exists ? $payment->statusKey() : null;
            $status = ($current?->isFinal() && ! $incoming->isFinal()) ? $current : $incoming;

            $payment->fill([
                'payment_type_id' => PaymentType::idFor($factory->key()),
                'payment_status_id' => PaymentStatus::idFor($status),
                'date' => $this->date(Arr::get($mpPayment, 'date_approved') ?? Arr::get($mpPayment, 'date_created')),
                'authorization_code' => $details->authorizationCode,
                'card_name' => $details->cardName,
                'card_numbers' => $details->cardNumbers,
                'expire_date' => $details->expireDate,
                'subtotal' => $subtotal,
                'iva' => $iva,
                'total' => $total,
                'response' => json_encode(Arr::only($mpPayment, self::RESPONSE_FIELDS), JSON_UNESCAPED_UNICODE),
            ])->save();

            foreach ($orders as $order) {
                $order->payment()->associate($payment);
                $order->save();
            }

            return $payment->refresh();
        });
    }

    /**
     * @return array{0: float, 1: float, 2: float} subtotal, iva, total
     */
    public function breakdown(float $total): array
    {
        $total = round($total, 4);

        if (! config('payments.charges_include_iva', true)) {
            return [$total, 0.0, $total];
        }

        $rate = (float) config('payments.iva_rate', 0.16);
        $subtotal = round($total / (1 + $rate), 4);

        return [$subtotal, round($total - $subtotal, 4), $total];
    }

    protected function normalize(PaymentTypeKey|string $type): ?PaymentTypeKey
    {
        $key = $type instanceof PaymentTypeKey
            ? $type
            : (self::ALIASES[$type] ?? PaymentTypeKey::tryFrom($type));

        return ($key !== null && isset($this->factories[$key->value])) ? $key : null;
    }

    protected function date(mixed $value): ?CarbonImmutable
    {
        return is_string($value) && $value !== '' ? CarbonImmutable::parse($value) : null;
    }
}
