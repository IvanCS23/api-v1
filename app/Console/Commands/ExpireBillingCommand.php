<?php

namespace App\Console\Commands;

use App\Services\Subscriptions\OrderConfirmationService;
use App\Services\Subscriptions\SubscriptionService;
use Illuminate\Console\Command;

/**
 * Marca como vencidos los paquetes y suscripciones cuya vigencia terminó y
 * cancela las órdenes pendientes de más de 48 h (antes, una última consulta a
 * Mercado Pago por si se pagaron). Programarlo diario (por ejemplo a las
 * 00:15 hora de México).
 */
class ExpireBillingCommand extends Command
{
    protected $signature = 'billing:expire';

    protected $description = 'Vence paquetes de timbres y suscripciones anuales cuya vigencia terminó y cancela órdenes pendientes abandonadas';

    public function handle(SubscriptionService $subscriptions, OrderConfirmationService $orders): int
    {
        // Primero las órdenes: una pagada en la última revisión no debe vencerse.
        $abandoned = $orders->expireAbandoned();
        $result = $subscriptions->expireDue();

        $this->info("Paquetes vencidos: {$result['packages']}. Suscripciones vencidas: {$result['subscriptions']}.");
        $this->info(sprintf(
            'Órdenes pendientes de más de %d h: %d canceladas, %d pagadas en la última revisión, %d sin revisar.',
            OrderConfirmationService::ABANDONED_AFTER_HOURS,
            $abandoned['cancelled'],
            $abandoned['activated'],
            $abandoned['unchecked'],
        ));

        return self::SUCCESS;
    }
}
