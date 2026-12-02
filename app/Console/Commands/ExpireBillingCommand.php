<?php

namespace App\Console\Commands;

use App\Services\Subscriptions\SubscriptionService;
use Illuminate\Console\Command;

/**
 * Marca como vencidos los paquetes y suscripciones cuya vigencia terminó.
 * Programarlo diario (por ejemplo a las 00:15 hora de México).
 */
class ExpireBillingCommand extends Command
{
    protected $signature = 'billing:expire';

    protected $description = 'Vence paquetes de timbres y suscripciones anuales cuya vigencia terminó';

    public function handle(SubscriptionService $subscriptions): int
    {
        $result = $subscriptions->expireDue();

        $this->info("Paquetes vencidos: {$result['packages']}. Suscripciones vencidas: {$result['subscriptions']}.");

        return self::SUCCESS;
    }
}
