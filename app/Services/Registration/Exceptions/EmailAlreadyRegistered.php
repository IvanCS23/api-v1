<?php

namespace App\Services\Registration\Exceptions;

use RuntimeException;

/** Registro de clientes: el correo ya pertenece a una cuenta. */
final class EmailAlreadyRegistered extends RuntimeException
{
    public const MESSAGE = 'Ese correo ya tiene cuenta. Inicia sesión.';

    public function __construct()
    {
        parent::__construct(self::MESSAGE);
    }
}
