<?php

namespace App\Http\Controllers\Api;

use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Http\Resources\Billing\BillResource;
use App\Models\Bill;
use App\Models\User;
use App\Services\Bills\BillService;
use App\Services\Registration\Exceptions\TrialAlreadyGranted;
use App\Services\Registration\Exceptions\TrialNotAvailableInLive;
use App\Services\Registration\Exceptions\TrialRequirementsMissing;
use App\Services\Registration\TrialPackageService;
use App\Support\Billing\PacEnvironment;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Validation\Rule;

/**
 * Saldo de facturas de la empresa y su historial de timbres (FAC-21). El
 * saldo se gasta al emitir (InvoiceBills); aquí sólo se lee, salvo activar
 * la prueba.
 *
 * GET  /api/billing/stamps          saldo, aviso (low|exhausted) y estado de la prueba
 * GET  /api/billing/bills           historial paginado + count (los que consumen saldo)
 * POST /api/billing/trial/activate  activa la prueba (sólo client, una vez por empresa)
 */
class BillController extends Controller
{
    public function __construct(
        private readonly BillService $bills,
        private readonly TrialPackageService $trials,
    ) {}

    public function stamps(Request $request): JsonResponse
    {
        $this->authorize('viewAny', Bill::class);

        return response()->json($this->stampsPayload($request->user('api')));
    }

    public function activateTrial(Request $request): JsonResponse
    {
        $user = $request->user('api');
        abort_unless($user->role === UserRole::Client && $user->company_id !== null, 403);

        try {
            $this->trials->activate($user);
        } catch (TrialAlreadyGranted) {
            return response()->json([
                'code' => 'TRIAL_ALREADY_USED',
                'message' => 'Tu empresa ya activó su prueba; sólo se puede una vez.',
            ], 409);
        } catch (TrialNotAvailableInLive) {
            return response()->json([
                'code' => 'TRIAL_NOT_AVAILABLE_IN_LIVE',
                'message' => 'Tu empresa ya emite facturas con validez fiscal; la prueba sólo sirve antes de ese paso.',
            ], 409);
        } catch (TrialRequirementsMissing $e) {
            return response()->json([
                'code' => 'TRIAL_REQUIREMENTS_MISSING',
                'message' => 'Todavía no puedes activar la prueba: faltan requisitos.',
                'missing_requirements' => $e->missing,
            ], 422);
        }

        return response()->json($this->stampsPayload($user), 201);
    }

    /**
     * @return array{stamp_balance: array<string, mixed>, trial: array<string, mixed>}
     */
    private function stampsPayload(User $user): array
    {
        $owner = $this->bills->ownerFor($user);
        // Registro de clientes: el saldo que puede gastar la empresa en su
        // ambiente (la prueba sólo cuenta en Test).
        $environment = PacEnvironment::forCompany($owner->id);
        $balance = $this->bills->balanceFor($owner, $environment);

        return [
            'stamp_balance' => $balance->toArray(),
            'trial' => $this->trials->stateFor($owner, $user, $balance),
        ];
    }

    public function index(Request $request): AnonymousResourceCollection
    {
        $this->authorize('viewAny', Bill::class);

        $filters = $request->validate([
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', Rule::in([10, 20, 50, 100])],
        ]);

        $owner = $this->bills->ownerFor($request->user('api'));

        return BillResource::collection(
            $this->bills->historyFor($owner)
                ->paginate($filters['per_page'] ?? 20)
                ->withQueryString(),
        )->additional(['count' => $this->bills->countFor($owner)]);
    }
}
