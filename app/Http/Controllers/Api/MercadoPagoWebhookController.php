<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Subscriptions\MercadoPagoSignature;
use App\Services\Subscriptions\MercadoPagoWebhookService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * POST /api/webhooks/mercadopago (sin autenticación; se valida la firma).
 *
 * - Firma inválida → 401.
 * - Error al consultar Mercado Pago → 500, para que Mercado Pago reintente.
 * - Cualquier otro caso → 200 (incluidos temas que no usamos).
 */
class MercadoPagoWebhookController extends Controller
{
    public function __construct(
        private readonly MercadoPagoSignature $signature,
        private readonly MercadoPagoWebhookService $webhooks,
    ) {}

    public function __invoke(Request $request): JsonResponse
    {
        if (! $this->signature->isValid($request)) {
            Log::warning('billing.mercadopago_webhook_rejected', [
                'reason' => match (true) {
                    blank(config('services.mercadopago.webhook_secret')) => 'webhook_secret_missing',
                    blank($request->header('x-signature')) => 'signature_header_missing',
                    default => 'signature_mismatch',
                },
            ]);

            return response()->json(['message' => 'Firma inválida.'], 401);
        }

        $topic = (string) ($request->input('type') ?? $request->query('type') ?? $request->query('topic') ?? '');
        $resourceId = $this->signature->dataId($request);

        if ($topic === '' || $resourceId === null) {
            return response()->json(['received' => true]);
        }

        try {
            $this->webhooks->handle($topic, $resourceId);
        } catch (Throwable $e) {
            Log::error('billing.mercadopago_webhook_failed', [
                'topic' => $topic,
                'resource_id' => $resourceId,
                'exception' => $e::class,
            ]);

            return response()->json(['message' => 'Error al procesar la notificación.'], 500);
        }

        return response()->json(['received' => true]);
    }
}
