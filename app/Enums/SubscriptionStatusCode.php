<?php

namespace App\Enums;

/**
 * Códigos de la tabla subscription_status.
 */
enum SubscriptionStatusCode: string
{
    case Pending = 'pending';
    case Active = 'active';
    case Expired = 'expired';
    case Cancelled = 'cancelled';
}
