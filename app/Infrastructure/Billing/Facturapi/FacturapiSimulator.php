<?php

namespace App\Infrastructure\Billing\Facturapi;

use App\Enums\TaxFactorType;
use App\Enums\TaxType;
use App\Models\FacturapiOrganization;
use App\Models\Invoice;
use App\Models\Scopes\CompanyScope;
use App\Services\Payments\InvoiceBalance;
use App\Services\Payments\PaymentTaxProrater;
use App\Services\Taxes\DecimalMath;
use App\Services\Taxes\LineTaxCalculator;
use App\Services\Taxes\TaxSpec;
use App\Support\Billing\PacSetupSimulation;
use App\Support\Sat\CsdCertificateReader;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

/**
 * Facturapi simulado (FACTURAPI_SIMULATE, sólo local y testing).
 *
 * FacturapiProvider y FacturapiOrganizationClient arman la misma petición de
 * siempre; aquí se responde sin red, con la forma de la API real, y ellos la
 * interpretan con su código normal. Por eso apagarlo no cambia nada más.
 *
 * Los comprobantes se guardan como JSON en el disco privado
 * (facturapi-simulado/{organización}/{id}.json). Nada de esto es un CFDI: el
 * id empieza con "sim_", el UUID con ceros y el XML y el PDF lo dicen.
 */
final class FacturapiSimulator
{
    public const DISK = 'local';

    public const DIRECTORY = 'facturapi-simulado';

    public const UUID_PREFIX = '00000000-0000-4000-8000-';

    public const LEGEND = 'CFDI SIMULADO, SIN VALIDEZ FISCAL';

    private const SAT_TAX_CODES = ['ISR' => '001', 'IVA' => '002', 'IEPS' => '003'];

    private function __construct(private readonly string $organizationId) {}

    /**
     * Petición con la misma interfaz que la real, sin llave y sin red: el
     * stub siempre responde, así que nunca se llega al transporte HTTP.
     */
    public static function request(string $baseUrl, string $organizationId): PendingRequest
    {
        $simulator = new self($organizationId);

        return Http::baseUrl($baseUrl)
            ->acceptJson()
            ->stub([fn (Request $request) => $simulator->respond($request)]);
    }

    private function respond(Request $request): mixed
    {
        // El path de la URL base (/v2) no forma parte de la ruta.
        $path = (string) parse_url($request->url(), PHP_URL_PATH);
        $path = preg_match('#/(invoices|organizations)(/.*)?$#', $path, $m) === 1 ? $m[0] : $path;
        parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
        $method = $request->method();

        if ($path === '/organizations/me' || preg_match('#^/organizations/[^/]+(?:/(legal|certificate|logo))?$#', $path, $m) === 1) {
            return Http::response($this->organization($m[1] ?? null, $request));
        }

        if (preg_match('#^/organizations/[^/]+/apikeys/test$#', $path) === 1) {
            return Http::response((string) json_encode(PacSetupSimulation::TEST_KEY), 200, ['Content-Type' => 'application/json']);
        }

        if ($path === '/invoices') {
            return $method === 'POST'
                ? Http::response($this->create($this->json($request)))
                : Http::response($this->search($query));
        }

        if (preg_match('#^/invoices/([A-Za-z0-9_-]+)(?:/(.+))?$#', $path, $m) !== 1) {
            return $this->notFound('La ruta no existe en el simulador.', 'simulator_route_not_found');
        }

        $invoice = $this->load($m[1]);

        if ($invoice === null) {
            return $this->notFound('No se encontró el comprobante en el simulador.', 'invoice_not_found');
        }

        return match ($method.' '.($m[2] ?? '')) {
            'GET ' => Http::response($invoice),
            'PUT ' => $this->update($invoice, $this->json($request)),
            'DELETE ' => $this->cancel($invoice, $query),
            'POST stamp' => $this->stamp($invoice),
            // No se envía ningún correo.
            'POST email' => Http::response(['ok' => true]),
            'GET xml' => $this->file($this->cfdiXml($invoice), 'application/xml', $invoice),
            'GET pdf' => $this->file($this->pdf($this->cfdiLines($invoice)), 'application/pdf', $invoice),
            'GET cancellation_receipt/xml' => $this->receipt($invoice, 'xml'),
            'GET cancellation_receipt/pdf' => $this->receipt($invoice, 'pdf'),
            'GET payment-summary' => $this->paymentSummary($invoice, (string) ($query['amount'] ?? '0')),
            default => $this->notFound('La ruta no existe en el simulador.', 'simulator_route_not_found'),
        };
    }

    // --- comprobantes --------------------------------------------------------

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function create(array $payload): array
    {
        // Mismo comprobante para la misma llave: repetir no duplica.
        $key = (string) ($payload['idempotency_key'] ?? $payload['external_id'] ?? bin2hex(random_bytes(12)));
        $id = 'sim_'.substr(sha1($this->organizationId.'|'.$key), 0, 24);
        $existing = $this->load($id);

        if ($existing !== null) {
            return $existing;
        }

        $invoice = [
            'id' => $id,
            'created_at' => CarbonImmutable::now('UTC')->format('Y-m-d\TH:i:s.v\Z'),
            'organization' => $this->organizationId,
            'livemode' => false,
            'simulated' => true,
            'status' => 'draft',
            'cancellation_status' => 'none',
            'is_ready_to_stamp' => true,
            ...$this->fromPayload($payload),
        ];

        return $this->save(($payload['status'] ?? null) === 'draft' ? $invoice : $this->stamped($invoice));
    }

    /**
     * @param  array<string, mixed>  $invoice
     * @param  array<string, mixed>  $payload
     */
    private function update(array $invoice, array $payload): mixed
    {
        if ($invoice['status'] !== 'draft') {
            return Http::response(['message' => 'Sólo se puede editar un borrador.', 'code' => 'invoice_not_draft'], 400);
        }

        return Http::response($this->save([...$invoice, ...$this->fromPayload($payload)]));
    }

    /** @param  array<string, mixed>  $invoice */
    private function stamp(array $invoice): mixed
    {
        if ($invoice['status'] === 'canceled') {
            return Http::response(['message' => 'El comprobante está cancelado.', 'code' => 'invoice_canceled'], 400);
        }

        return Http::response($invoice['status'] === 'draft' ? $this->save($this->stamped($invoice)) : $invoice);
    }

    /**
     * @param  array<string, mixed>  $invoice
     * @param  array<string, mixed>  $query
     */
    private function cancel(array $invoice, array $query): mixed
    {
        if (! isset($invoice['uuid'])) {
            return Http::response(['message' => 'El comprobante no está timbrado.', 'code' => 'invoice_not_stamped'], 400);
        }

        return Http::response($this->save([
            ...$invoice,
            'status' => 'canceled',
            'cancellation_status' => 'accepted',
            'cancellation' => ['motive' => $query['motive'] ?? null, 'substitution' => $query['substitution'] ?? null],
        ]));
    }

    /**
     * @param  array<string, mixed>  $query
     * @return array<string, mixed>
     */
    private function search(array $query): array
    {
        $found = array_values(array_filter($this->all(), function (array $invoice) use ($query): bool {
            foreach (['external_id', 'series', 'folio_number'] as $field) {
                if (isset($query[$field]) && (string) ($invoice[$field] ?? '') !== (string) $query[$field]) {
                    return false;
                }
            }

            return true;
        }));

        return ['page' => 1, 'total_pages' => 1, 'total_results' => count($found), 'data' => $found];
    }

    /**
     * Lo mismo que calcula Facturapi para el documento relacionado de un
     * REP, con las reglas locales y la factura de esta empresa.
     *
     * @param  array<string, mixed>  $invoice
     */
    private function paymentSummary(array $invoice, string $amount): mixed
    {
        $local = Invoice::withoutGlobalScope(CompanyScope::class)
            ->where('pac_external_id', $invoice['id'])
            ->where('pac_organization_id', $this->organizationId)
            ->first();

        if ($local === null || ! isset($invoice['uuid'])) {
            return $this->notFound('No se encontró el comprobante en el simulador.', 'invoice_not_found');
        }

        $balance = app(InvoiceBalance::class);
        $names = array_flip(self::SAT_TAX_CODES);
        $prorated = app(PaymentTaxProrater::class)->prorate($local, $amount);

        return Http::response([
            'uuid' => $invoice['uuid'],
            'series' => $invoice['series'],
            'folio_number' => $invoice['folio_number'],
            'currency' => 'MXN',
            'installment' => $balance->issuedCount($local) + 1,
            'last_balance' => (float) DecimalMath::round($balance->fiscal($local), 2),
            'total' => $invoice['total'],
            'amount' => (float) $amount,
            'taxability' => $prorated['taxability'],
            'taxes' => array_map(fn (array $tax): array => [
                'base' => (float) $tax['base'],
                'type' => $names[$tax['tax']],
                'rate' => (float) ($tax['rate'] ?? 0),
                'factor' => ucfirst($tax['factor']),
                'withholding' => $tax['kind'] === TaxType::Retencion->value,
            ], $prorated['taxes']),
        ]);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function fromPayload(array $payload): array
    {
        return [
            'type' => $payload['type'] ?? 'I',
            'customer' => $payload['customer'] ?? null,
            'items' => $payload['items'] ?? [],
            'complements' => $payload['complements'] ?? [],
            'use' => $payload['use'] ?? null,
            'payment_form' => $payload['payment_form'] ?? null,
            'payment_method' => $payload['payment_method'] ?? 'PUE',
            'currency' => $payload['currency'] ?? 'MXN',
            'series' => $payload['series'] ?? null,
            'folio_number' => $payload['folio_number'] ?? null,
            'external_id' => $payload['external_id'] ?? null,
            'idempotency_key' => $payload['idempotency_key'] ?? null,
            'total' => (float) $this->total($payload['items'] ?? []),
        ];
    }

    /**
     * @param  array<string, mixed>  $invoice
     * @return array<string, mixed>
     */
    private function stamped(array $invoice): array
    {
        $uuid = self::UUID_PREFIX.substr(sha1($invoice['id']), 0, 12);
        unset($invoice['is_ready_to_stamp']);

        return [
            ...$invoice,
            'status' => 'valid',
            'uuid' => $uuid,
            'verification_url' => null,
            'stamp' => [
                // Como la real: hora del centro de México, sin offset.
                'date' => CarbonImmutable::now(FacturapiDates::DEFAULT_STAMP_TIMEZONE)->format('Y-m-d\TH:i:s'),
                'sat_cert_number' => '00000000000000000000',
                'signature' => 'SIMULADO',
                'sat_signature' => 'SIMULADO',
            ],
        ];
    }

    /**
     * Total del comprobante como el resumen del CFDI (mismas reglas que
     * DocumentTaxTotals): suma exacta y redondeo a 2 por grupo de impuesto.
     *
     * @param  array<int, array<string, mixed>>  $items
     */
    private function total(array $items): string
    {
        $subtotal = '0';
        $discount = '0';
        $groups = [];

        foreach ($items as $item) {
            $product = is_array($item['product'] ?? null) ? $item['product'] : [];
            $line = (new LineTaxCalculator)->calculate($item['quantity'] ?? 0, $product['price'] ?? 0, $item['discount'] ?? 0, array_map(
                fn (array $tax): TaxSpec => TaxSpec::fromArray([
                    'tax' => self::SAT_TAX_CODES[$tax['type']],
                    'kind' => ($tax['withholding'] ?? false) ? TaxType::Retencion : TaxType::Traslado,
                    'factor' => TaxFactorType::from(strtolower((string) ($tax['factor'] ?? 'Tasa'))),
                    'rate' => $tax['rate'] ?? 0,
                    'ieps_mode' => $tax['ieps_mode'] ?? null,
                ]),
                $product['taxes'] ?? [],
            ));

            $subtotal = DecimalMath::add($subtotal, $line['subtotal_exact']);
            $discount = DecimalMath::add($discount, $line['discount']);

            foreach ($line['taxes'] as $tax) {
                $key = implode('|', [$tax['tax'], $tax['kind'], $tax['factor'], $tax['rate'] ?? '']);
                $groups[$key] = DecimalMath::add($groups[$key] ?? '0', $tax['amount'] ?? '0');
            }
        }

        $total = DecimalMath::sub(DecimalMath::round($subtotal, 2), DecimalMath::round($discount, 2));

        foreach ($groups as $key => $sum) {
            $rounded = DecimalMath::round($sum, 2);
            $total = str_contains($key, '|'.TaxType::Retencion->value.'|')
                ? DecimalMath::sub($total, $rounded)
                : DecimalMath::add($total, $rounded);
        }

        return DecimalMath::round($total, 2);
    }

    // --- organización --------------------------------------------------------

    /**
     * La organización con lo que ya guarda la empresa y, encima, lo que
     * manda la petición (datos fiscales, CSD o logotipo).
     *
     * @return array<string, mixed>
     */
    private function organization(?string $operation, Request $request): array
    {
        $local = FacturapiOrganization::query()->where('organization_id', $this->organizationId)->first();

        $data = [
            'id' => $this->organizationId,
            'livemode' => false,
            'simulated' => true,
            'is_production_ready' => false,
            'pending_steps' => [],
            'legal' => [
                'name' => $local?->legal_trade_name,
                'legal_name' => $local?->legal_name,
                'tax_id' => $local?->legal_tax_id,
                'tax_system' => $local?->legal_tax_system,
                'support_email' => $local?->legal_support_email,
                'address' => ['zip' => $local?->legal_zip],
            ],
            'customization' => ['has_logo' => (bool) $local?->has_logo],
            'certificate' => [
                'has_certificate' => (bool) $local?->has_certificate,
                'serial_number' => $local?->certificate_serial_number,
                'expires_at' => $local?->certificate_expires_at?->toIso8601String(),
                'updated_at' => $local?->certificate_updated_at?->toIso8601String(),
            ],
        ];

        if ($operation === 'legal') {
            $data['legal'] = [...$data['legal'], ...$this->json($request)];
        }

        if ($operation === 'logo') {
            $data['customization']['has_logo'] = true;
        }

        if ($operation === 'certificate') {
            $cer = collect($request->data())->firstWhere('name', 'cer')['contents'] ?? '';
            $certificate = app(CsdCertificateReader::class)->read((string) $cer);
            $data['legal']['tax_id'] = $certificate->rfc;
            $data['certificate'] = [
                'has_certificate' => true,
                'serial_number' => $certificate->serialNumber,
                'expires_at' => $certificate->validTo->toIso8601String(),
                'updated_at' => CarbonImmutable::now('UTC')->toIso8601String(),
            ];
        }

        return $data;
    }

    // --- archivos ------------------------------------------------------------

    /** @param  array<string, mixed>  $invoice */
    private function file(string $contents, string $type, array $invoice): mixed
    {
        return isset($invoice['uuid'])
            ? Http::response($contents, 200, ['Content-Type' => $type])
            : Http::response(['message' => 'El comprobante no está timbrado.', 'code' => 'invoice_not_stamped'], 400);
    }

    /** @param  array<string, mixed>  $invoice */
    private function receipt(array $invoice, string $format): mixed
    {
        if ($invoice['status'] !== 'canceled') {
            return Http::response(['message' => 'El acuse todavía no está disponible.', 'code' => 'invoice_cancellation_receipt_unavailable'], 400);
        }

        if ($format === 'pdf') {
            return $this->file($this->pdf(['ACUSE DE CANCELACION SIMULADO', 'UUID: '.$invoice['uuid']]), 'application/pdf', $invoice);
        }

        return $this->file(sprintf(
            '<?xml version="1.0" encoding="UTF-8"?>'."\n".'<!-- %s -->'."\n"
            .'<Acuse Fecha="%s"><Folios><UUID>%s</UUID><EstatusUUID>201</EstatusUUID></Folios></Acuse>',
            self::LEGEND,
            CarbonImmutable::now(FacturapiDates::DEFAULT_STAMP_TIMEZONE)->format('Y-m-d\TH:i:s'),
            $invoice['uuid'],
        ), 'application/xml', $invoice);
    }

    /**
     * No usa los espacios de nombres del SAT a propósito: ningún validador
     * lo puede tomar por un CFDI.
     *
     * @param  array<string, mixed>  $invoice
     */
    private function cfdiXml(array $invoice): string
    {
        $e = fn (mixed $value): string => htmlspecialchars((string) $value, ENT_XML1 | ENT_QUOTES, 'UTF-8');

        $concepts = implode('', array_map(fn (array $item): string => sprintf(
            '<Concepto Cantidad="%s" Descripcion="%s" ValorUnitario="%s"/>',
            $e($item['quantity'] ?? ''),
            $e($item['product']['description'] ?? ''),
            $e($item['product']['price'] ?? ''),
        ), $invoice['items'] ?? []));

        return sprintf(
            '<?xml version="1.0" encoding="UTF-8"?>'."\n".'<!-- %1$s -->'."\n"
            .'<Comprobante Aviso="%1$s" TipoDeComprobante="%2$s" Serie="%3$s" Folio="%4$s" Moneda="%5$s" Total="%6$s">'
            .'<Receptor Nombre="%7$s" Rfc="%8$s"/><Conceptos>%9$s</Conceptos>'
            .'<Complemento><TimbreFiscalDigital UUID="%10$s" FechaTimbrado="%11$s" SelloSAT="SIMULADO"/></Complemento></Comprobante>',
            self::LEGEND,
            $e($invoice['type'] ?? 'I'),
            $e($invoice['series'] ?? ''),
            $e($invoice['folio_number'] ?? ''),
            $e($invoice['currency'] ?? ''),
            number_format((float) $invoice['total'], 2, '.', ''),
            $e($invoice['customer']['legal_name'] ?? ''),
            $e($invoice['customer']['tax_id'] ?? ''),
            $concepts,
            $e($invoice['uuid'] ?? ''),
            $e($invoice['stamp']['date'] ?? ''),
        );
    }

    /**
     * @param  array<string, mixed>  $invoice
     * @return list<string>
     */
    private function cfdiLines(array $invoice): array
    {
        return [
            'Folio: '.($invoice['series'] ?? '').' '.($invoice['folio_number'] ?? ''),
            'Receptor: '.($invoice['customer']['legal_name'] ?? '').' ('.($invoice['customer']['tax_id'] ?? '').')',
            'UUID: '.($invoice['uuid'] ?? ''),
            ...array_map(fn (array $item): string => ($item['quantity'] ?? '').' x '.mb_substr((string) ($item['product']['description'] ?? ''), 0, 70), array_slice($invoice['items'] ?? [], 0, 30)),
            'Total: $'.number_format((float) $invoice['total'], 2).' '.($invoice['currency'] ?? ''),
        ];
    }

    /**
     * PDF mínimo de una página, con la leyenda arriba.
     *
     * @param  list<string>  $lines
     */
    private function pdf(array $lines): string
    {
        $text = fn (string $line): string => str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], (string) mb_convert_encoding($line, 'Windows-1252', 'UTF-8'));
        $stream = 'BT /F1 16 Tf 50 740 Td 0.8 0 0 rg ('.$text(self::LEGEND).") Tj 0 g /F1 11 Tf 0 -34 Td 16 TL\n"
            .implode('', array_map(fn (string $line): string => '('.$text($line).") Tj T*\n", $lines)).'ET';

        $objects = [
            '<< /Type /Catalog /Pages 2 0 R >>',
            '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
            '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] /Contents 4 0 R /Resources << /Font << /F1 5 0 R >> >> >>',
            '<< /Length '.strlen($stream)." >>\nstream\n{$stream}\nendstream",
            '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>',
        ];

        $pdf = "%PDF-1.4\n";
        $offsets = [];

        foreach ($objects as $i => $object) {
            $offsets[] = strlen($pdf);
            $pdf .= ($i + 1)." 0 obj\n{$object}\nendobj\n";
        }

        $xref = strlen($pdf);
        $pdf .= "xref\n0 ".(count($objects) + 1)."\n0000000000 65535 f \n"
            .implode('', array_map(fn (int $offset): string => sprintf("%010d 00000 n \n", $offset), $offsets));

        return $pdf.'trailer << /Size '.(count($objects) + 1)." /Root 1 0 R >>\nstartxref\n{$xref}\n%%EOF\n";
    }

    // --- almacenamiento ------------------------------------------------------

    private function directory(): string
    {
        return self::DIRECTORY.'/'.preg_replace('/[^A-Za-z0-9_-]/', '', $this->organizationId);
    }

    /**
     * @param  array<string, mixed>  $invoice
     * @return array<string, mixed>
     */
    private function save(array $invoice): array
    {
        Storage::disk(self::DISK)->put($this->directory()."/{$invoice['id']}.json", (string) json_encode($invoice, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));

        return $invoice;
    }

    /** @return array<string, mixed>|null */
    private function load(string $id): ?array
    {
        $contents = Storage::disk(self::DISK)->get($this->directory()."/{$id}.json");
        $invoice = is_string($contents) ? json_decode($contents, true) : null;

        return is_array($invoice) ? $invoice : null;
    }

    /** @return list<array<string, mixed>> */
    private function all(): array
    {
        return array_values(array_filter(array_map(
            fn (string $file): ?array => $this->load(basename($file, '.json')),
            Storage::disk(self::DISK)->files($this->directory()),
        )));
    }

    /** @return array<string, mixed> */
    private function json(Request $request): array
    {
        $data = json_decode($request->body(), true);

        return is_array($data) ? $data : [];
    }

    private function notFound(string $message, string $code): mixed
    {
        return Http::response(['message' => $message, 'code' => $code], 404);
    }
}
