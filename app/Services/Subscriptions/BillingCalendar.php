<?php

namespace App\Services\Subscriptions;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * Fechas de vigencia en hora de México. Un periodo de 12 meses que empieza
 * el 30/11/2026 termina el 29/11/2027 (inclusive).
 */
class BillingCalendar
{
    public const TIMEZONE = 'America/Mexico_City';

    /** Días mínimos antes del vencimiento para desactivar la autorrenovación. */
    public const AUTO_RENEW_NOTICE_DAYS = 7;

    /** Días de espera tras el vencimiento para que llegue el cobro de renovación. */
    public const RENEWAL_GRACE_DAYS = 3;

    public function today(): CarbonImmutable
    {
        return CarbonImmutable::now(self::TIMEZONE)->startOfDay();
    }

    public function periodEnd(CarbonInterface $start, int $months): CarbonImmutable
    {
        return CarbonImmutable::parse($start->toDateString(), self::TIMEZONE)
            ->addMonthsNoOverflow($months)
            ->subDay();
    }

    /**
     * Último día en que se puede desactivar la autorrenovación.
     */
    public function autoRenewDeadline(CarbonInterface $endDate): CarbonImmutable
    {
        return CarbonImmutable::parse($endDate->toDateString(), self::TIMEZONE)
            ->subDays(self::AUTO_RENEW_NOTICE_DAYS);
    }
}
