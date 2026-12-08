<?php

namespace App\Services\Bills\Exceptions;

use App\Enums\BillStatusKey;
use LogicException;

class InvalidBillTransition extends LogicException
{
    public static function between(?BillStatusKey $from, BillStatusKey $to): self
    {
        return new self(sprintf('No se puede pasar una factura de %s a %s.', $from?->value ?? 'desconocido', $to->value));
    }
}
