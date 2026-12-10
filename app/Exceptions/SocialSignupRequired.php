<?php

namespace App\Exceptions;

use App\Services\Auth\SocialSignupProfile;
use RuntimeException;

/**
 * Registro de clientes: el callback del login social no encontró usuario
 * con ese correo verificado; en vez de account_not_found se ofrece crear la
 * cuenta (ticket de registro).
 */
final class SocialSignupRequired extends RuntimeException
{
    public function __construct(public readonly SocialSignupProfile $profile)
    {
        parent::__construct('No hay cuenta con ese correo: se puede registrar.');
    }
}
