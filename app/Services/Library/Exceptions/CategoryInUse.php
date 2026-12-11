<?php

namespace App\Services\Library\Exceptions;

use RuntimeException;

/** 409 LIBRARY_CATEGORY_IN_USE: la categoría tiene recursos o tips. */
class CategoryInUse extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('La categoría tiene recursos o tips; muévelos o bórralos primero.');
    }

    public function errorCode(): string
    {
        return 'LIBRARY_CATEGORY_IN_USE';
    }
}
