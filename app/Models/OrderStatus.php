<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class OrderStatus extends Model
{
    protected $table = 'order_status';

    protected $fillable = ['name'];

    public function orders(): HasMany
    {
        return $this->hasMany(Order::class, 'order_status_id');
    }

    public static function idFor(?string $name): ?int
    {
        if ($name === null || $name === '') {
            return null;
        }

        $id = static::query()->where('name', $name)->value('id');

        return $id === null ? null : (int) $id;
    }
}
