<?php

namespace App\Models;

use App\Enums\PaymentStatusKey;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class PaymentStatus extends Model
{
    protected $table = 'payment_status';

    protected $fillable = ['name'];

    public function payments(): HasMany
    {
        return $this->hasMany(OrderPayment::class, 'payment_status_id');
    }

    public function key(): ?PaymentStatusKey
    {
        return PaymentStatusKey::tryFrom($this->name);
    }

    public static function idFor(PaymentStatusKey $key): int
    {
        return (int) static::query()->where('name', $key->value)->valueOrFail('id');
    }
}
