<?php

namespace App\Services\Registration;

use App\Enums\CompanyPacSetupStatus;
use App\Enums\UserRole;
use App\Jobs\Registration\ProvisionCompanyOrganization;
use App\Models\Company;

/**
 * Registro de clientes: encola el alta de la organización de Facturapi
 * cuando la empresa cumple las dos condiciones (datos fiscales capturados
 * y un client con el correo verificado), sin importar cuál llegó primero.
 * Las empresas del operador (pac_setup_status NULL) nunca se tocan.
 */
final class OrganizationProvisioningDispatcher
{
    public function dispatchIfReady(?Company $company): bool
    {
        if ($company === null || ! $this->ready($company)) {
            return false;
        }

        ProvisionCompanyOrganization::dispatch($company->id)->afterCommit();

        return true;
    }

    private function ready(Company $company): bool
    {
        return $company->pac_setup_status === CompanyPacSetupStatus::Pending
            && $company->hasFiscalIdentity()
            && $company->users()
                ->where('role', UserRole::Client->value)
                ->whereNotNull('email_verified_at')
                ->exists();
    }
}
