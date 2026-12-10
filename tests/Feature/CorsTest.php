<?php

use function Pest\Laravel\call;
use function Pest\Laravel\withHeaders;

/*
 * CORS: el único origen permitido es FRONTEND_URL (el mismo valor que
 * config('app.frontend_url')). Nada de '*' ni de patrones (Tailscale,
 * localhost con cualquier puerto).
 */

function corsPreflight(string $origin, string $method = 'POST', string $headers = 'authorization,content-type')
{
    return call('OPTIONS', '/api/login', server: [
        'HTTP_ORIGIN' => $origin,
        'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => $method,
        'HTTP_ACCESS_CONTROL_REQUEST_HEADERS' => $headers,
    ]);
}

test('el único origen permitido es FRONTEND_URL', function () {
    expect(config('cors.allowed_origins'))->toBe([rtrim((string) config('app.frontend_url'), '/')])
        ->and(config('cors.allowed_origins'))->not->toContain('*')
        ->and(config('cors.allowed_origins_patterns'))->toBe([])
        ->and(config('cors.allowed_methods'))->toBe(['GET', 'POST', 'PUT', 'PATCH', 'DELETE'])
        ->and(config('cors.allowed_headers'))->toBe(['Accept', 'Authorization', 'Content-Type'])
        ->and(config('cors.supports_credentials'))->toBeFalse();
});

test('el preflight desde FRONTEND_URL recibe los encabezados CORS', function () {
    $origin = config('cors.allowed_origins.0');

    $response = corsPreflight($origin)->assertNoContent();

    expect($response->headers->get('Access-Control-Allow-Origin'))->toBe($origin)
        ->and($response->headers->get('Access-Control-Allow-Methods'))->toContain('POST')
        ->and(strtolower((string) $response->headers->get('Access-Control-Allow-Headers')))->toContain('authorization');
});

test('una petición desde FRONTEND_URL lleva Access-Control-Allow-Origin', function () {
    $origin = config('cors.allowed_origins.0');

    $response = withHeaders(['Origin' => $origin])->postJson('/api/login', []);

    expect($response->headers->get('Access-Control-Allow-Origin'))->toBe($origin);
});

/*
 * Con un solo origen permitido, el middleware (fruitcake/php-cors) responde
 * siempre Access-Control-Allow-Origin: FRONTEND_URL, venga de donde venga la
 * petición; el navegador bloquea porque no coincide con su origen. Lo que
 * importa es que el origen ajeno nunca se refleje ni aparezca '*'.
 */
test('otros orígenes no quedan permitidos', function (string $origin) {
    $allowed = config('cors.allowed_origins.0');

    foreach ([corsPreflight($origin), withHeaders(['Origin' => $origin])->postJson('/api/login', [])] as $response) {
        expect($response->headers->get('Access-Control-Allow-Origin'))->toBeIn([null, $allowed])
            ->not->toBe($origin)
            ->not->toBe('*');
    }
})->with([
    'dominio ajeno' => ['https://atacante.example'],
    'IP de Tailscale' => ['http://100.64.0.10:3000'],
    'otro puerto local' => ['http://127.0.0.1:4000'],
    'null' => ['null'],
]);

test('un método o encabezado que la app no usa no se anuncia', function () {
    $response = corsPreflight(config('cors.allowed_origins.0'), 'POST', 'x-otro-encabezado');

    expect(strtolower((string) $response->headers->get('Access-Control-Allow-Headers')))->not->toContain('x-otro-encabezado');
});
