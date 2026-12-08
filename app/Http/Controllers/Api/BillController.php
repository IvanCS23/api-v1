<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\Billing\BillResource;
use App\Models\Bill;
use App\Services\Bills\BillService;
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

        return response()->json(['stamp_balance' => $this->bills->balanceFor($owner)->toArray()]);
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
