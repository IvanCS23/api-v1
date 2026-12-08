<?php

namespace App\Services\Bills\Exceptions;

use App\Enums\BillStatusKey;
use LogicException;

/**
 * La factura ya consumió su timbre (bill stamped o cancelled): no se aparta otro.
 */
class InvoiceAlreadyBilled extends LogicException
{
    public static function for(int $invoiceId, ?BillStatusKey $status): self
    {
        return new self(sprintf(
            'La factura %d ya tiene un registro de timbrado en estado %s; no se aparta otro.',
            $invoiceId,
            $status?->value ?? 'desconocido',
        ));
    }
}
