<?php

namespace App\Policies;

use App\Enums\Permission;
use App\Models\User;
use App\Services\Users\RoleService;

/**
 * Saldo de facturas y registro de timbres (tabla bills, FAC-21). Solo
 * lectura: los escribe BillService desde el timbrado.
 *
 * - bills.view (RoleService): todos los roles.
 * - Siempre los de la empresa del usuario: el saldo y el historial se piden
 *   para BillService::ownerFor($user), así que un registro ajeno nunca aparece.
 */
class BillPolicy
{
    public function __construct(private readonly RoleService $roles) {}

    public function viewAny(User $user): bool
    {
        return $this->roles->allows($user, Permission::BillsView);
    }
}
