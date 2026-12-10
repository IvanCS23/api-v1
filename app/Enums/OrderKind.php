<?php

namespace App\Enums;

enum OrderKind: string
{
    /** Compra única de un paquete de timbres (Checkout Pro). */
    case Package = 'package';

    /** Primer cobro de la suscripción anual. */
    case Subscription = 'subscription';

    /** Cobro automático de renovación de la suscripción anual. */
    case SubscriptionRenewal = 'subscription_renewal';

    /** Registro de clientes: paquete de prueba, monto 0, pagada al crearse. */
    case Trial = 'trial';
}
