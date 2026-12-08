<?php

namespace App\Enums;

/**
 * Estado de una factura registrada. El valor coincide con bill_status.name.
 */
enum BillStatusKey: string
{
    case Pending = 'pending';     // timbre apartado, timbrado en curso
    case Stamped = 'stamped';     // CFDI timbrado
    case Cancelled = 'cancelled'; // CFDI cancelado: el timbre NO se regresa
    case Failed = 'failed';       // el PAC rechazó: el timbre se libera

    /**
     * Estados que consumen una factura del paquete.
     *
     * @return list<string>
     */
    public static function consuming(): array
    {
        return [self::Pending->value, self::Stamped->value, self::Cancelled->value];
    }

    public function consumesStamp(): bool
    {
        return in_array($this->value, self::consuming(), true);
    }

    public function canTransitionTo(self $next): bool
    {
        return match ($this) {
            self::Pending => in_array($next, [self::Stamped, self::Failed], true),
            self::Stamped => $next === self::Cancelled,
            self::Cancelled, self::Failed => false,
        };
    }
}
