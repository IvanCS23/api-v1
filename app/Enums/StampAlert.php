<?php

namespace App\Enums;

/**
 * Aviso que se devuelve en la respuesta de la API.
 */
enum StampAlert: string
{
    case Low = 'low';             // quedan pocas facturas
    case Exhausted = 'exhausted'; // se terminaron las facturas de los paquetes

    public function message(): string
    {
        return match ($this) {
            self::Low => 'Te quedan pocas facturas en tu paquete.',
            self::Exhausted => 'Se terminaron las facturas de tu paquete. Contrata uno nuevo para seguir facturando.',
        };
    }
}
