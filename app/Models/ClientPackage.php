<?php

namespace App\Models;

use App\Enums\ClientPackageStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Paquete de timbres comprado por un usuario Client (tabla
 * clients_has_packages). Vigente de start_date a end_date, inclusive; al
 * vencer, los timbres no usados se pierden.
 */
class ClientPackage extends Model
{
    protected $table = 'clients_has_packages';

    protected $fillable = [
        'user_id',
        'company_id',
        'package_id',
        'order_id',
        'status',
        'stamps_total',
        'stamps_used',
        'start_date',
        'end_date',
    ];

    protected function casts(): array
    {
        return [
            'status' => ClientPackageStatus::class,
            'stamps_total' => 'integer',
            'stamps_used' => 'integer',
            'start_date' => 'date',
            'end_date' => 'date',
        ];
    }

    public function package(): BelongsTo
    {
        return $this->belongsTo(Package::class);
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    // FAC-21: el saldo de un paquete lo calcula BillService (bills), no
    // stamps_used; por eso este modelo ya no ofrece remaining().
}
