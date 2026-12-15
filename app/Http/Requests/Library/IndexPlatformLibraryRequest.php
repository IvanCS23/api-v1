<?php

namespace App\Http\Requests\Library;

use App\Http\Requests\Library\Concerns\AuthorizesLibraryManagement;

/**
 * GET /api/platform/library (sólo el operador): los mismos filtros que la
 * lista de lectura, pero la respuesta trae el contenido (Administración ›
 * Recursos lo muestra en la tabla).
 */
class IndexPlatformLibraryRequest extends IndexLibraryRequest
{
    use AuthorizesLibraryManagement;
}
