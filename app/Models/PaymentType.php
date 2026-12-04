<?php

namespace App\Models;

use App\Enums\PaymentTypeKey;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class PaymentType extends Model
{
    protected $table = 'payment_type';

    protected $fillable = ['name'];

    public function payments(): HasMany
    {
        return $this->hasMany(OrderPayment::class, 'payment_type_id');
    }

    public function key(): ?PaymentTypeKey
    {
        return PaymentTypeKey::tryFrom($this->name);
    }

    public static function idFor(PaymentTypeKey $key): int
    {
        return (int) static::query()->where('name', $key->value)->valueOrFail('id');
    }
}
