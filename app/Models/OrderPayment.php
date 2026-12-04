<?php

namespace App\Models;

use App\Enums\PaymentStatusKey;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class OrderPayment extends Model
{
    protected $table = 'payment';

    protected $fillable = [
        'payment_type_id',
        'payment_status_id',
        'mp_payment_id',
        'date',
        'authorization_code',
        'response',
        'expire_date',
        'card_name',
        'card_numbers',
        'subtotal',
        'iva',
        'total',
    ];

    // La respuesta cruda de MP no se expone por API.
    protected $hidden = ['response'];

    protected function casts(): array
    {
        return [
            'date' => 'datetime',
            'expire_date' => 'datetime',
            'subtotal' => 'decimal:4',
            'iva' => 'decimal:4',
            'total' => 'decimal:4',
        ];
    }

    public function type(): BelongsTo
    {
        return $this->belongsTo(PaymentType::class, 'payment_type_id');
    }

    public function status(): BelongsTo
    {
        return $this->belongsTo(PaymentStatus::class, 'payment_status_id');
    }

    public function orders(): HasMany
    {
        return $this->hasMany(Order::class, 'payment_id');
    }

    public function statusKey(): ?PaymentStatusKey
    {
        return $this->status?->key();
    }
}
