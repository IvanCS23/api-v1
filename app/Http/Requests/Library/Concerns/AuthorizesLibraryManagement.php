<?php

namespace App\Http\Requests\Library\Concerns;

use Illuminate\Support\Facades\Gate;

/**
 * Biblioteca: escritura sólo del operador de la plataforma (Gate
 * manage-library = LibraryAccess::canManage). Se autoriza en la petición y no
 * con el middleware `can:` de la ruta: Laravel ordena `Authorize` antes que
 * `password.current`, y un usuario con must_change_password recibiría este
 * 403 en lugar de PASSWORD_CHANGE_REQUIRED. La autorización corre antes de
 * validar: quien no es operador recibe 403, nunca 422.
 */
trait AuthorizesLibraryManagement
{
    public function authorize(): bool
    {
        Gate::authorize('manage-library');

        return true;
    }
}
