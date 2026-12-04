<?php

namespace App\Http\Resources\Billing;

use App\Models\Order;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Pago de Mercado Pago (tabla payment) con su tipo, estado y órdenes.
 * Nunca expone `response` (la respuesta guardada de Mercado Pago).
 * card_numbers ya viene enmascarado ("**** 1234").
 */
class OrderPaymentResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $type = $this->type?->key();

        return [
            'id' => $this->id,
            'mp_payment_id' => $this->mp_payment_id,
            'type' => $type?->value,
            'type_label' => $type?->label(),
            'status' => $this->status?->name,
            'date' => $this->date?->toIso8601String(),
            'authorization_code' => $this->authorization_code,
            'expire_date' => $this->expire_date?->toIso8601String(),
            'card_name' => $this->card_name,
            'card_numbers' => $this->card_numbers,
            'subtotal' => $this->subtotal,
            'iva' => $this->iva,
            'total' => $this->total,
            'orders' => $this->whenLoaded('orders', fn () => $this->orders->map(fn (Order $order): array => [
                'id' => $order->id,
                'package' => $order->package?->name,
                'kind' => $order->kind->value,
                'status' => $order->status->value,
                'amount' => (string) $order->amount,
                'currency' => $order->currency,
                'paid_at' => $order->paid_at?->toIso8601String(),
            ])->all()),
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
