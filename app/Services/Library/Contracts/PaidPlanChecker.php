<?php

namespace App\Services\Library\Contracts;

/**
 * ¿La empresa tiene un plan COMPRADO vigente? (paquete comprado o suscripción activa;
 * el paquete de prueba no cuenta). Decide el acceso a los recursos de paga.
 */
interface PaidPlanChecker
{
    public function hasPurchasedPlan(int $companyId): bool;
}
