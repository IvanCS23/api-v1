<?php

namespace App\Models;

use App\Enums\SubscriptionStatusCode;
use Illuminate\Database\Eloquent\Model;

class SubscriptionStatus extends Model
{
    protected $table = 'subscription_status';

    protected $fillable = ['code', 'name'];

    public static function idFor(SubscriptionStatusCode $code): int
    {
        return (int) static::query()->where('code', $code->value)->value('id');
    }
}
