<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\Billing\OrderPaymentResource;
use App\Models\OrderPayment;
use App\Services\Payments\OrderPaymentQuery;
use App\Services\Payments\PaymentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Validation\Rule;

/**
 * Pagos de Mercado Pago de paquetes y suscripciones (solo lectura). Los pagos
 * REP de facturas PPD están en /api/payments (PaymentController).
 *
 * GET /api/billing/payment-methods   métodos que se ofrecen en el checkout
 * GET /api/billing/payments          pagos visibles para el usuario
 * GET /api/billing/payments/{id}     detalle, con tipo, estado y órdenes
 */
class BillingPaymentController extends Controller
{
    public function __construct(
        private readonly PaymentService $payments,
        private readonly OrderPaymentQuery $query,
    ) {}

    public function methods(): JsonResponse
    {
        return response()->json(['data' => $this->payments->availableMethods()]);
    }

    public function index(Request $request): AnonymousResourceCollection
    {
        $this->authorize('viewAny', OrderPayment::class);

        $filters = $request->validate([
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', Rule::in([10, 20, 50, 100])],
        ]);

        return OrderPaymentResource::collection(
            $this->query->visibleTo($request->user('api'))
                ->orderByDesc('date')
                ->orderByDesc('id')
                ->paginate($filters['per_page'] ?? 20)
                ->withQueryString(),
        );
    }

    public function show(Request $request, int $id): OrderPaymentResource
    {
        $this->authorize('viewAny', OrderPayment::class);

        $payment = $this->query->visibleTo($request->user('api'))->findOrFail($id);
        $this->authorize('view', $payment);

        return new OrderPaymentResource($payment);
    }
}
