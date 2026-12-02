<?php

namespace App\Enums;

enum ClientPackageStatus: string
{
    case Active = 'active';

    /** Terminó su año: los timbres no usados se pierden. */
    case Expired = 'expired';
}
