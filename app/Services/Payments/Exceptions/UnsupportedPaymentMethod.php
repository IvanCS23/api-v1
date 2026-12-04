<?php

namespace App\Services\Payments\Exceptions;

use RuntimeException;

class UnsupportedPaymentMethod extends RuntimeException
{
    public static function for(string $type): self
    {
        return new self("Método de pago no soportado: {$type}");
    }
}
