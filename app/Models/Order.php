<?php

namespace App\Models;

use App\Enums\OrderKind;
use App\Enums\OrderStatus;
use App\Models\Concerns\HasPaymentRelations;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Un cobro de Mercado Pago: compra de paquete, primer cobro o renovación
 * de la suscripción.
 */
class Order extends Model
{
    use HasPaymentRelations;

    protected $fillable = [
        'user_id',
        'company_id',
        'package_id',
        'kind',
        'status',
        'amount',
        'currency',
        'mp_preference_id',
        'mp_preapproval_id',
        'mp_payment_id',
        'paid_at',
    ];

    protected function casts(): array
    {
        return [
            'kind' => OrderKind::class,
            'status' => OrderStatus::class,
            'amount' => 'decimal:2',
            'paid_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function package(): BelongsTo
    {
        return $this->belongsTo(Package::class);
    }
}
