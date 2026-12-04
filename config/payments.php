<?php

use App\Services\Payments\Factories\AccountMoneyPaymentFactory;
use App\Services\Payments\Factories\BankTransferPaymentFactory;
use App\Services\Payments\Factories\CashPaymentFactory;
use App\Services\Payments\Factories\CreditCardPaymentFactory;
use App\Services\Payments\Factories\DebitCardPaymentFactory;

return [

    /*
    |--------------------------------------------------------------------------
    | Métodos de pago registrados
    |--------------------------------------------------------------------------
    |
    | Cada entrada es una fábrica concreta (Abstract Factory). PaymentService
    | (el contexto) las registra al arrancar. Para agregar un método nuevo:
    | crear la fábrica + sus productos, agregarla aquí y sembrar su fila en
    | payment_type. Para desactivar uno, quitarlo de esta lista.
    |
    */
    'methods' => [
        CreditCardPaymentFactory::class,
        DebitCardPaymentFactory::class,
        CashPaymentFactory::class,
        BankTransferPaymentFactory::class,
        AccountMoneyPaymentFactory::class,
    ],

    // Tasa de IVA aplicada al desglose subtotal/iva/total.
    'iva_rate' => (float) env('PAYMENTS_IVA_RATE', 0.16),

    // true: lo cobrado por Mercado Pago ya incluye IVA y se desglosa
    // (subtotal = total / (1 + tasa)). false: iva = 0 y subtotal = total.
    'charges_include_iva' => (bool) env('PAYMENTS_CHARGES_INCLUDE_IVA', true),

    // Mensualidades máximas permitidas con tarjeta de crédito en Checkout Pro.
    'max_installments' => (int) env('PAYMENTS_MAX_INSTALLMENTS', 1),
];
