<?php

use App\Services\Subscriptions\MercadoPagoWebhookService;
use Illuminate\Foundation\Inspiring;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Reprocesa un pago de paquete que Mercado Pago aprobó y la app no recibió.
// Consulta el pago y aplica las mismas validaciones del webhook; repetirlo no
// acredita dos veces.
Artisan::command('billing:confirm-payment {payment : Número de operación de Mercado Pago}', function (MercadoPagoWebhookService $webhooks) {
    $payment = (string) $this->argument('payment');

    if (! ctype_digit($payment)) {
        $this->error('El número de operación sólo lleva dígitos.');

        return 1;
    }

    try {
        $result = $webhooks->reprocessPayment($payment);
    } catch (RequestException $e) {
        $this->error("Mercado Pago respondió {$e->response->status()} al consultar el pago {$payment}.");

        return 1;
    }

    if (in_array($result, ['paid', 'already_paid'], true)) {
        $this->info($result === 'paid' ? "Pago {$payment} acreditado." : "El pago {$payment} ya estaba acreditado; no se hizo nada.");

        return 0;
    }

    $this->error("El pago {$payment} no se acreditó: {$result}.");

    return 1;
})->purpose('Vuelve a procesar un pago de Mercado Pago ya aprobado');

// Vence paquetes de timbres y suscripciones anuales (ExpireBillingCommand).
Schedule::command('billing:expire')->dailyAt('00:15')->timezone('America/Mexico_City');

// Hosting compartido sin Supervisor (Hostinger Business): un worker corto por
// minuto vacía la cola y termina. withoutOverlapping(2): si uno se alarga, el
// siguiente minuto se salta; el candado vence a los 2 minutos si el proceso
// muere. Ver DEPLOYMENT.md, "Hostinger (hosting compartido)".
Schedule::command('queue:work database --stop-when-empty --max-time=50 --tries=3 --sleep=1')
    ->everyMinute()->withoutOverlapping(2)->runInBackground();
