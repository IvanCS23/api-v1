<?php

namespace App\Models\Concerns;

use App\Models\OrderPayment;
use App\Models\OrderStatus;
use App\Models\Package;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * Para usar en App\Models\Order: relaciones del diagrama de Pagos y Órdenes
 * y sincronización de order_status_id a partir de la columna status existente.
 *
 * orders.package_id sigue mandando; orders_has_packages se mantiene como
 * espejo: backfill en la migración y, para órdenes nuevas, al crearlas.
 */
trait HasPaymentRelations
{
    public static function bootHasPaymentRelations(): void
    {
        static::saving(function ($order) {
            if ($order->isDirty('status') || $order->order_status_id === null) {
                $status = $order->status instanceof \BackedEnum ? $order->status->value : $order->status;
                $order->order_status_id = OrderStatus::idFor($status);
            }
        });

        static::created(function ($order) {
            if ($order->package_id !== null) {
                $order->packages()->syncWithoutDetaching([$order->package_id]);
            }
        });
    }

    public function payment(): BelongsTo
    {
        return $this->belongsTo(OrderPayment::class, 'payment_id');
    }

    public function orderStatus(): BelongsTo
    {
        return $this->belongsTo(OrderStatus::class, 'order_status_id');
    }

    public function packages(): BelongsToMany
    {
        return $this->belongsToMany(Package::class, 'orders_has_packages', 'orders_id', 'packages_id');
    }
}
