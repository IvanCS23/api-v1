<?php

namespace App\Enums;

/**
 * Estados de un pago. El valor coincide con payment_status.name y con el
 * campo status de Mercado Pago.
 */
enum PaymentStatusKey: string
{
    case Pending = 'pending';
    case Approved = 'approved';
    case Authorized = 'authorized';
    case InProcess = 'in_process';
    case InMediation = 'in_mediation';
    case Rejected = 'rejected';
    case Cancelled = 'cancelled';
    case Refunded = 'refunded';
    case ChargedBack = 'charged_back';

    public static function fromMercadoPago(?string $status): self
    {
        return self::tryFrom((string) $status) ?? self::Pending;
    }

    public function isPaid(): bool
    {
        return $this === self::Approved;
    }

    public function isFinal(): bool
    {
        return in_array($this, [self::Approved, self::Rejected, self::Cancelled, self::Refunded, self::ChargedBack], true);
    }
}
