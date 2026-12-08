<?php

namespace App\Http\Controllers\Concerns;

use App\Http\Resources\Billing\InvoiceBillingResource;
use App\Models\Invoice;
use App\Services\Bills\InvoiceBills;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * FAC-21: la respuesta de emitir incluye el saldo de facturas de la empresa
 * ya recalculado (aviso low/exhausted). Se agrega al mismo objeto, sin
 * envolver el recurso en "data" (JsonResource::withoutWrapping).
 */
trait RespondsWithStampBalance
{
    protected function withStampBalance(InvoiceBillingResource $resource, Invoice $invoice, Request $request): JsonResponse
    {
        return response()->json(array_merge(
            $resource->resolve($request),
            ['stamp_balance' => app(InvoiceBills::class)->balanceFor($invoice)->toArray()],
        ));
    }
}
