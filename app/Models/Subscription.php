<?php

namespace App\Models;

use App\Enums\SubscriptionStatusCode;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Suscripción anual (Premium) de un usuario Client, cobrada por Mercado
 * Pago con autorrenovación (preapproval).
 */
class Subscription extends Model
{
    protected $fillable = [
        'user_id',
        'company_id',
        'package_id',
        'subscription_status_id',
        'order_id',
        'start_date',
        'end_date',
        'auto_renew',
        'auto_renew_changed_at',
        'mp_preapproval_id',
    ];

    protected function casts(): array
    {
        return [
            'start_date' => 'date',
            'end_date' => 'date',
            'auto_renew' => 'boolean',
            'auto_renew_changed_at' => 'datetime',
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

    public function status(): BelongsTo
    {
        return $this->belongsTo(SubscriptionStatus::class, 'subscription_status_id');
    }

    public function hasStatus(SubscriptionStatusCode $code): bool
    {
        return $this->status?->code === $code->value;
    }
}
