<?php

namespace App\Models;

use App\Enums\BillStatusKey;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class BillStatus extends Model
{
    protected $table = 'bill_status';

    protected $fillable = ['name'];

    public function bills(): HasMany
    {
        return $this->hasMany(Bill::class, 'bill_status_id');
    }

    public function key(): ?BillStatusKey
    {
        return BillStatusKey::tryFrom($this->name);
    }

    public static function idFor(BillStatusKey $key): int
    {
        return (int) static::query()->where('name', $key->value)->valueOrFail('id');
    }

    /**
     * @param  list<string>  $names
     * @return list<int>
     */
    public static function idsFor(array $names): array
    {
        return static::query()->whereIn('name', $names)->pluck('id')->map(fn ($id) => (int) $id)->all();
    }
}
