<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Vence paquetes de timbres y suscripciones anuales (ExpireBillingCommand).
Schedule::command('billing:expire')->dailyAt('00:15')->timezone('America/Mexico_City');
