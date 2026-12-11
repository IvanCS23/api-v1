<?php

namespace App\Services\Library;

use App\Services\Bills\ContractedPlans;
use App\Services\Bills\Data\ContractedPlan;
use App\Services\Library\Contracts\PaidPlanChecker;

/**
 * Implementación sobre la única fuente de planes vigentes (FAC-22).
 *
 * La vigencia es la de ContractedPlans::activeFor (paquetes activos dentro de
 * sus fechas y suscripciones activas, con la gracia de la autorrenovación).
 * Sin ambiente, activeFor incluye el paquete de prueba del registro de
 * clientes (packages.is_trial → ContractedPlan::$trial), que aquí NO cuenta.
 * Un paquete comprado vigente cuenta aunque ya no le queden timbres.
 */
class ContractedPlansPaidPlanChecker implements PaidPlanChecker
{
    public function __construct(protected ContractedPlans $plans) {}

    public function hasPurchasedPlan(int $companyId): bool
    {
        foreach ($this->plans->activeFor($companyId) as $plan) {
            /** @var ContractedPlan $plan */
            if (! $plan->trial) {
                return true;
            }
        }

        return false;
    }
}
