<?php

namespace App\Http\Controllers\Api\Registration;

use App\Enums\CompanyPacSetupStatus;
use App\Enums\UserRole;
use App\Exceptions\Company\CompanyFiscalException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Registration\CompleteRegistrationRequest;
use App\Http\Resources\CompanyResource;
use App\Models\Company;
use App\Services\Company\UpdateCompanyFiscalDataService;
use App\Services\Registration\OrganizationProvisioningDispatcher;
use App\Support\Registration\PacSetupState;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Registro de clientes.
 *
 * POST /api/registration/fiscal-data        datos fiscales por primera vez
 *   (guardar local, sin Facturapi). Con el correo verificado encola el alta.
 * POST /api/registration/pac-setup/retry    reintentar un alta fallida
 *   (sólo el client de la empresa; límite pac-setup-retry).
 */
class CompleteRegistrationController extends Controller
{
    public function __construct(private readonly OrganizationProvisioningDispatcher $provisioning) {}

    public function store(CompleteRegistrationRequest $request, UpdateCompanyFiscalDataService $service): JsonResponse
    {
        $user = $request->user('api');

        try {
            $company = $service->completeLocally($user, $user->company, $request->validated());
        } catch (CompanyFiscalException $e) {
            return response()->json($e->toResponseArray(), $e->status);
        }

        $this->provisioning->dispatchIfReady($company);

        return response()->json(['company' => new CompanyResource($company->refresh())]);
    }

    public function retry(Request $request): JsonResponse
    {
        $user = $request->user('api');
        $company = $user->company;
        abort_unless($user->role === UserRole::Client && $company !== null && $user->can('updateFiscal', $company), 403);

        $retried = DB::transaction(function () use ($company): ?JsonResponse {
            $locked = Company::query()->whereKey($company->id)->lockForUpdate()->firstOrFail();

            if ($locked->pac_setup_status !== CompanyPacSetupStatus::Failed) {
                return response()->json([
                    'code' => 'COMPANY_PAC_SETUP_NOT_FAILED',
                    'message' => 'El alta de tu organización de facturación no está en error; no hay nada que reintentar.',
                ], 409);
            }

            if ($locked->pac_setup_error === PacSetupState::NAME_CONFLICT) {
                return response()->json([
                    'code' => 'COMPANY_PAC_SETUP_NEEDS_SUPPORT',
                    'message' => PacSetupState::MESSAGES[PacSetupState::NAME_CONFLICT],
                ], 409);
            }

            $locked->forceFill([
                'pac_setup_status' => CompanyPacSetupStatus::Pending,
                'pac_setup_error' => null,
                'pac_setup_updated_at' => now(),
            ])->save();

            return null;
        });

        if ($retried !== null) {
            return $retried;
        }

        $company->refresh();
        $this->provisioning->dispatchIfReady($company);

        return response()->json(['pac_setup' => PacSetupState::toArray($company)], 202);
    }
}
