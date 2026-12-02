<?php

namespace App\Services\Subscriptions;

use Illuminate\Http\Request;

/**
 * Valida el header x-signature de los webhooks de Mercado Pago.
 *
 * Header:   x-signature: ts=1704908010,v1=<hmac hex>
 * Mensaje:  id:{data.id};request-id:{x-request-id};ts:{ts};
 * Firma:    HMAC-SHA256 en hexadecimal con la clave secreta de webhooks.
 *
 * Reglas de Mercado Pago: si data.id es alfanumérico va en minúsculas, y si
 * falta data.id o x-request-id, esa parte se omite del mensaje.
 *
 * No se rechaza por antigüedad del `ts`: Mercado Pago reintenta durante
 * horas. Repetir una notificación no hace daño porque cada una se confirma
 * consultando la API y su procesamiento es idempotente.
 */
class MercadoPagoSignature
{
    public function isValid(Request $request): bool
    {
        $secret = (string) config('services.mercadopago.webhook_secret');
        $header = (string) $request->header('x-signature', '');

        if ($secret === '' || $header === '') {
            return false;
        }

        $parts = $this->parseHeader($header);
        $ts = $parts['ts'] ?? null;
        $v1 = $parts['v1'] ?? null;

        if ($ts === null || $v1 === null || ! ctype_digit($ts)) {
            return false;
        }

        $expected = hash_hmac('sha256', $this->manifest($request, $ts), $secret);

        return hash_equals($expected, strtolower($v1));
    }

    /**
     * PHP convierte el punto de `data.id` en guion bajo dentro de $_GET, por
     * eso se busca `data_id` y, si no está, `data.id` en el cuerpo.
     */
    public function dataId(Request $request): ?string
    {
        $id = $request->query('data_id') ?? $request->input('data.id');

        if ($id === null || $id === '') {
            return null;
        }

        $id = (string) $id;

        return ctype_alnum($id) ? strtolower($id) : $id;
    }

    private function manifest(Request $request, string $ts): string
    {
        $manifest = '';
        $dataId = $this->dataId($request);
        $requestId = $request->header('x-request-id');

        if ($dataId !== null) {
            $manifest .= "id:{$dataId};";
        }

        if (filled($requestId)) {
            $manifest .= "request-id:{$requestId};";
        }

        return $manifest."ts:{$ts};";
    }

    /**
     * @return array<string, string>
     */
    private function parseHeader(string $header): array
    {
        $parts = [];

        foreach (explode(',', $header) as $part) {
            [$key, $value] = array_pad(explode('=', trim($part), 2), 2, null);

            if ($key !== null && $value !== null) {
                $parts[trim($key)] = trim($value);
            }
        }

        return $parts;
    }
}
