<?php

namespace App\Enums;

/**
 * Códigos de la tabla package_type.
 */
enum PackageTypeCode: string
{
    /** Pago único; timbres con vigencia de un año. */
    case Package = 'package';

    /** Suscripción anual con autorrenovación. */
    case Subscription = 'subscription';
}
