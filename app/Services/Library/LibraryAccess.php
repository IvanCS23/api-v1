<?php

namespace App\Services\Library;

use App\Models\Library;
use App\Models\User;
use App\Services\Library\Contracts\PaidPlanChecker;

/**
 * Reglas de acceso a la biblioteca:
 * - leer: cualquier usuario activo autenticado;
 * - contenido de paga: empresa con plan comprado vigente, o el operador de la plataforma;
 * - escribir: solo el operador de la plataforma (users.is_platform_admin).
 */
class LibraryAccess
{
    /** @var array<int, bool> */
    protected array $paidCache = [];

    public function __construct(protected PaidPlanChecker $checker) {}

    public function canManage(User $user): bool
    {
        return (bool) $user->is_platform_admin;
    }

    public function canViewPaid(User $user): bool
    {
        if ($this->canManage($user)) {
            return true;
        }

        $companyId = (int) $user->company_id;

        return $this->paidCache[$companyId] ??= $this->checker->hasPurchasedPlan($companyId);
    }

    public function canViewContent(User $user, Library $resource): bool
    {
        return ! $resource->isPaid() || $this->canViewPaid($user);
    }
}
