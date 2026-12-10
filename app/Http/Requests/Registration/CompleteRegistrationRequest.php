<?php

namespace App\Http\Requests\Registration;

use App\Enums\UserRole;
use App\Http\Requests\UpdateCompanyFiscalRequest;

/**
 * Registro de clientes — /registro/completar. Mismo formato que
 * PUT /api/company/fiscal (las reglas del SAT las aplica el servicio con
 * issuerIssues), pero sólo para el client de la empresa.
 */
class CompleteRegistrationRequest extends UpdateCompanyFiscalRequest
{
    public function authorize(): bool
    {
        $user = $this->user('api');

        return $user !== null
            && $user->role === UserRole::Client
            && $user->company !== null
            && $user->can('updateFiscal', $user->company);
    }
}
