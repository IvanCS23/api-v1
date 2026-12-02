<?php

use App\Services\Subscriptions\MercadoPagoSignature;
use Illuminate\Http\Request;
use Tests\TestCase;

// Sin base de datos: solo arma peticiones y calcula HMAC.
uses(TestCase::class);

/*
 * Mercado Pago firma: HMAC-SHA256("id:{data.id};request-id:{x-request-id};ts:{ts};")
 * y lo manda como `x-signature: ts=...,v1=...`.
 */

function mpSignatureHeader(string $manifest, string $secret = 'secreto-webhook', string $ts = '1704908010'): string
{
    return "ts={$ts},v1=".hash_hmac('sha256', $manifest, $secret);
}

function mpSignatureRequest(?string $dataId, array $headers): Request
{
    $query = $dataId === null ? '' : '?'.http_build_query(['data.id' => $dataId, 'type' => 'payment']);
    $server = [];

    foreach ($headers as $name => $value) {
        $server['HTTP_'.strtoupper(str_replace('-', '_', $name))] = $value;
    }

    return Request::create('/api/webhooks/mercadopago'.$query, 'POST', [], [], [], $server);
}

beforeEach(function () {
    config(['services.mercadopago.webhook_secret' => 'secreto-webhook']);
});

test('una firma válida se acepta', function () {
    $request = mpSignatureRequest('123456', [
        'x-request-id' => 'req-1',
        'x-signature' => mpSignatureHeader('id:123456;request-id:req-1;ts:1704908010;'),
    ]);

    expect(app(MercadoPagoSignature::class)->isValid($request))->toBeTrue()
        ->and(app(MercadoPagoSignature::class)->dataId($request))->toBe('123456');
});

test('el v1 en mayúsculas también se acepta', function () {
    $header = 'ts=1704908010,v1='.strtoupper(hash_hmac('sha256', 'id:123456;request-id:req-1;ts:1704908010;', 'secreto-webhook'));
    $request = mpSignatureRequest('123456', ['x-request-id' => 'req-1', 'x-signature' => $header]);

    expect(app(MercadoPagoSignature::class)->isValid($request))->toBeTrue();
});

test('si se altera data.id la firma no coincide', function () {
    $request = mpSignatureRequest('999999', [
        'x-request-id' => 'req-1',
        'x-signature' => mpSignatureHeader('id:123456;request-id:req-1;ts:1704908010;'),
    ]);

    expect(app(MercadoPagoSignature::class)->isValid($request))->toBeFalse();
});

test('si se alteran x-request-id o ts la firma no coincide', function () {
    $signature = mpSignatureHeader('id:123456;request-id:req-1;ts:1704908010;');
    $tamperedTs = str_replace('ts=1704908010', 'ts=1704908011', $signature);

    expect(app(MercadoPagoSignature::class)->isValid(mpSignatureRequest('123456', ['x-request-id' => 'req-2', 'x-signature' => $signature])))->toBeFalse()
        ->and(app(MercadoPagoSignature::class)->isValid(mpSignatureRequest('123456', ['x-request-id' => 'req-1', 'x-signature' => $tamperedTs])))->toBeFalse();
});

test('un data.id alfanumérico en mayúsculas se firma en minúsculas', function () {
    $request = mpSignatureRequest('ABC123DEF', [
        'x-request-id' => 'req-1',
        'x-signature' => mpSignatureHeader('id:abc123def;request-id:req-1;ts:1704908010;'),
    ]);
    $signedUppercase = mpSignatureRequest('ABC123DEF', [
        'x-request-id' => 'req-1',
        'x-signature' => mpSignatureHeader('id:ABC123DEF;request-id:req-1;ts:1704908010;'),
    ]);

    expect(app(MercadoPagoSignature::class)->isValid($request))->toBeTrue()
        ->and(app(MercadoPagoSignature::class)->dataId($request))->toBe('abc123def')
        ->and(app(MercadoPagoSignature::class)->isValid($signedUppercase))->toBeFalse();
});

test('sin x-request-id esa parte se omite del mensaje', function () {
    $request = mpSignatureRequest('123456', [
        'x-signature' => mpSignatureHeader('id:123456;ts:1704908010;'),
    ]);
    // Firmado con request-id pero la petición no lo trae: no coincide.
    $missing = mpSignatureRequest('123456', [
        'x-signature' => mpSignatureHeader('id:123456;request-id:req-1;ts:1704908010;'),
    ]);

    expect(app(MercadoPagoSignature::class)->isValid($request))->toBeTrue()
        ->and(app(MercadoPagoSignature::class)->isValid($missing))->toBeFalse();
});

test('sin data.id esa parte se omite del mensaje', function () {
    $request = mpSignatureRequest(null, [
        'x-request-id' => 'req-1',
        'x-signature' => mpSignatureHeader('request-id:req-1;ts:1704908010;'),
    ]);

    expect(app(MercadoPagoSignature::class)->isValid($request))->toBeTrue()
        ->and(app(MercadoPagoSignature::class)->dataId($request))->toBeNull();
});

test('sin el header x-signature se rechaza', function () {
    $request = mpSignatureRequest('123456', ['x-request-id' => 'req-1']);

    expect(app(MercadoPagoSignature::class)->isValid($request))->toBeFalse();
});

test('un header mal formado se rechaza', function (string $header) {
    $request = mpSignatureRequest('123456', ['x-request-id' => 'req-1', 'x-signature' => $header]);

    expect(app(MercadoPagoSignature::class)->isValid($request))->toBeFalse();
})->with([
    'sin ts' => ['v1=abc'],
    'sin v1' => ['ts=1704908010'],
    'ts no numérico' => ['ts=ayer,v1=abc'],
    'basura' => ['firma'],
]);

test('con el secreto vacío se rechaza todo, aunque la firma use ese secreto', function (?string $secret) {
    config(['services.mercadopago.webhook_secret' => $secret]);
    $request = mpSignatureRequest('123456', [
        'x-request-id' => 'req-1',
        'x-signature' => mpSignatureHeader('id:123456;request-id:req-1;ts:1704908010;', ''),
    ]);

    expect(app(MercadoPagoSignature::class)->isValid($request))->toBeFalse();
})->with([
    'cadena vacía' => [''],
    'null' => [null],
]);
