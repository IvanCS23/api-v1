<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\Billing\BillResource;
use App\Models\Bill;
use App\Services\Bills\BillService;
use App\Services\Bills\Data\ContractedPlan;
use App\Services\Bills\Data\StampBalance;
use App\Support\Billing\PacEnvironment;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Validation\Rule;

/**
 * Saldo de facturas de la empresa y su historial de timbres (FAC-21). Solo
 * lectura: el saldo se gasta al emitir (InvoiceBills).
 *
 * GET /api/billing/stamps   saldo y aviso (low|exhausted) de la empresa del usuario
 * GET /api/billing/bills    historial paginado + count (los que consumen saldo)
 */
class BillController extends Controller
{
    public function __construct(private readonly BillService $bills) {}

    public function stamps(Request $request): JsonResponse
    {
        $this->authorize('viewAny', Bill::class);

        $owner = $this->bills->ownerFor($request->user('api'));
        // Registro de clientes: el saldo que puede gastar la empresa en su
        // ambiente (la prueba sólo cuenta en Test).
        $environment = PacEnvironment::forCompany($owner->id);
        $balance = $this->bills->balanceFor($owner, $environment);

        return response()->json([
            'stamp_balance' => $balance->toArray(),
            'trial' => $this->trial($balance),
        ]);
    }

    /**
     * Registro de clientes: paquete de prueba vigente, para el aviso "modo
     * prueba: facturas sin validez fiscal". null si no hay (o en Live).
     *
     * @return array{active: true, total: int, used: int, remaining: int, expires_at: ?string}|null
     */
    private function trial(StampBalance $balance): ?array
    {
        $trial = collect($balance->plans)->first(fn (ContractedPlan $plan): bool => $plan->trial);

        return $trial === null ? null : [
            'active' => true,
            'total' => (int) $trial->total,
            'used' => $trial->used,
            'remaining' => (int) $trial->remaining(),
            'expires_at' => $trial->expiresAt?->toDateString(),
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
