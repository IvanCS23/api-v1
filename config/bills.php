<?php

return [

    // Aviso de "pocas facturas": cuando lo que queda es <= este % del total contratado
    // en los paquetes activos (Básico 10 → 2, Empresario 50 → 10).
    'low_balance_percent' => (int) env('BILLS_LOW_BALANCE_PERCENT', 20),

    // Emitir exige paquete o suscripción vigente con facturas (FAC-21).
    // A propósito NO se lee de .env: no hay forma de apagarlo en un servidor.
    // Solo Tests\TestCase lo apaga para las pruebas que no son de saldo.
    'enforce' => true,

];
