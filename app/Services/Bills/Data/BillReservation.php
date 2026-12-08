<?php

namespace App\Services\Bills\Data;

use App\Models\Bill;

/**
 * Resultado de apartar una factura: el registro creado y el saldo ya descontado.
 */
final readonly class BillReservation
{
    public function __construct(
        public Bill $bill,
        public StampBalance $balance,
    ) {}
}
