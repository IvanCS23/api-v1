<?php

namespace App\Enums;

/**
 * Tipo de recurso. El valor coincide con library_type.name.
 */
enum LibraryTypeKey: string
{
    case Free = 'free';
    case Paid = 'paid';

    public function label(): string
    {
        return match ($this) {
            self::Free => 'Gratuito',
            self::Paid => 'De paga',
        };
    }
}
