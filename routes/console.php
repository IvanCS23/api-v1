<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Vence paquetes de timbres y suscripciones anuales (ExpireBillingCommand).
Schedule::command('billing:expire')->dailyAt('00:15')->timezone('America/Mexico_City');

// Hosting compartido sin Supervisor (Hostinger Business): un worker corto por
// minuto vacía la cola y termina. withoutOverlapping(2): si uno se alarga, el
// siguiente minuto se salta; el candado vence a los 2 minutos si el proceso
// muere. Ver DEPLOYMENT.md, "Hostinger (hosting compartido)".
Schedule::command('queue:work database --stop-when-empty --max-time=50 --tries=3 --sleep=1')
    ->everyMinute()->withoutOverlapping(2)->runInBackground();
