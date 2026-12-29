<?php

namespace App\Services\Subscriptions;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;

/**
 * Cliente HTTP mínimo para la API de Mercado Pago. Usa el Http de Laravel
 * (no el SDK) para poder probarlo con Http::fake().
 *
 * - Checkout Pro (pago único):   POST /checkout/preferences
 * - Suscripciones (recurrente):  POST /preapproval, PUT /preapproval/{id}
 * - Consultas para webhooks:     GET /v1/payments/{id},
 *                                GET /v1/payments/search, GET /authorized_payments/search (confirmar al regresar),
 *                                GET /authorized_payments/{id},
 *                                GET /preapproval/{id}
 *
 * El access token nunca se registra en logs ni se expone al frontend.
 */
class MercadoPagoClient
{
    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function createPreference(array $payload, string $idempotencyKey): array
    {
        return $this->request()
            ->withHeaders(['X-Idempotency-Key' => $idempotencyKey])
            ->post('/checkout/preferences', $payload)
            ->throw()
            ->json();
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function createPreapproval(array $payload, string $idempotencyKey): array
    {
        return $this->request()
            ->withHeaders(['X-Idempotency-Key' => $idempotencyKey])
            ->post('/preapproval', $payload)
            ->throw()
            ->json();
    }

    /**
     * `paused` detiene los cobros y se puede reactivar con `authorized`;
     * `cancelled` es definitivo.
     *
     * @return array<string, mixed>
     */
    public function updatePreapprovalStatus(string $preapprovalId, string $status): array
    {
        return $this->request()
            ->put('/preapproval/'.rawurlencode($preapprovalId), ['status' => $status])
            ->throw()
            ->json();
    }

    /**
     * @return array<string, mixed>
     */
    public function getPreapproval(string $preapprovalId): array
    {
        return $this->request()->get('/preapproval/'.rawurlencode($preapprovalId))->throw()->json();
    }

    /**
     * @return array<string, mixed>
     */
    public function getPayment(string $paymentId): array
    {
        return $this->request()->get('/v1/payments/'.rawurlencode($paymentId))->throw()->json();
    }

    /**
     * @return array<string, mixed>
     */
    public function getAuthorizedPayment(string $authorizedPaymentId): array
    {
        return $this->request()->get('/authorized_payments/'.rawurlencode($authorizedPaymentId))->throw()->json();
    }

    /**
     * Pagos de una orden de Checkout Pro, del más reciente al más viejo.
     * Los resultados traen el mismo detalle que GET /v1/payments/{id}.
     *
     * @return list<array<string, mixed>>
     */
    public function searchPayments(string $externalReference): array
    {
        return $this->results($this->request()->get('/v1/payments/search', [
            'external_reference' => $externalReference,
            'sort' => 'date_created',
            'criteria' => 'desc',
        ])->throw()->json('results'));
    }

    /**
     * Cobros de un preapproval. Cada uno trae lo mismo que
     * GET /authorized_payments/{id}.
     *
     * @return list<array<string, mixed>>
     */
    public function searchAuthorizedPayments(string $preapprovalId): array
    {
        return $this->results($this->request()->get('/authorized_payments/search', [
            'preapproval_id' => $preapprovalId,
        ])->throw()->json('results'));
    }

    public function isConfigured(): bool
    {
        return filled(config('services.mercadopago.access_token'));
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function results(mixed $results): array
    {
        return is_array($results) ? array_values(array_filter($results, 'is_array')) : [];
    }

    private function request(): PendingRequest
    {
        return Http::baseUrl((string) config('services.mercadopago.base_url'))
            ->withToken((string) config('services.mercadopago.access_token'))
            ->acceptJson()
            ->asJson()
            ->timeout((int) config('services.mercadopago.timeout', 15))
            ->connectTimeout(5);
    }
}
