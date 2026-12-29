<?php

namespace App\Infrastructure\Billing\Facturapi;

use App\Contracts\Billing\PacProvider;
use App\Data\Billing\PacInvoiceDraftResult;
use App\Data\Billing\PacInvoiceRequest;
use App\Data\Billing\PacInvoiceResult;
use App\Enums\TaxFactorType;
use App\Enums\TaxType;
use App\Exceptions\Billing\CancellationReceiptUnavailableException;
use App\Exceptions\Billing\InvoiceFiscalSnapshotIncompleteException;
use App\Exceptions\Billing\PacAmbiguousInvoiceMatchException;
use App\Exceptions\Billing\PacAuthenticationException;
use App\Exceptions\Billing\PacConfigurationException;
use App\Exceptions\Billing\PacConflictException;
use App\Exceptions\Billing\PacEmailNotSentException;
use App\Exceptions\Billing\PacInvoiceNotFoundException;
use App\Exceptions\Billing\PacOperationInProgressException;
use App\Exceptions\Billing\PacRateLimitException;
use App\Exceptions\Billing\PacUnavailableException;
use App\Exceptions\Billing\PacUnexpectedEnvironmentException;
use App\Exceptions\Billing\PacUnexpectedResponseException;
use App\Exceptions\Billing\PacValidationException;
use App\Models\InvoiceItem;
use App\Models\InvoiceItemTax;
use App\Support\Billing\InvoiceFolio;
use App\Support\Billing\PacCredentialGuard;
use App\Support\Billing\PacEnvironment;
use App\Support\Billing\PacSetupSimulation;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use SensitiveParameter;

/**
 * Adaptador HTTP hacia Facturapi. Fase 6.1: infraestructura de
 * transporte. Fase 6.2.1: payload/respuesta auditados y corregidos
 * contra el contrato oficial (docs.facturapi.io/api/). Fase 6.2.2:
 * `payment_form`/`payment_method` agregados al payload, y
 * `findInvoiceByExternalId()` agregado usando el endpoint oficial de
 * listado (`GET /invoices?external_id=...`). Fase 6.2.4:
 * `createDraftInvoice()`/`retrieveDraftInvoice()` agregados
 * (`status: "draft"`, el mecanismo real de prevalidación de
 * Facturapi — no existe `dry_run`), con verificación explícita de
 * `livemode === false` antes de aceptar cualquier respuesta — ver el
 * reporte de entrega de cada fase para el detalle completo.
 *
 * No importa el SDK oficial de Facturapi (a propósito, ver PacProvider):
 * usa únicamente `Illuminate\Support\Facades\Http`.
 */
class FacturapiProvider implements PacProvider
{
    /** Fase 6.30: tope documentado de POST /invoices/{id}/email. */
    public const MAX_EMAIL_RECIPIENTS = 10;

    /**
     * Mapea el catálogo SAT c_Impuesto (`InvoiceItem::tax_code`) al
     * nombre de impuesto que espera `product.taxes[].type` en el
     * contrato oficial de Facturapi (ej. "IVA"), que documenta un
     * nombre, no el código numérico SAT.
     */
    private const TAX_CODE_NAMES = [
        '001' => 'ISR',
        '002' => 'IVA',
        '003' => 'IEPS',
    ];

    public function __construct(
        private readonly string $baseUrl,
        #[SensitiveParameter] private readonly ?string $apiKey,
        private readonly int $timeout,
        private readonly int $connectTimeout,
        // Fase 6.31: ambiente con el que se opera (antes, el modo global).
        private readonly ?string $environment = PacEnvironment::TEST,
        private readonly ?string $stampTimezone = FacturapiDates::DEFAULT_STAMP_TIMEZONE,
        private readonly ?string $organizationId = null,
        private readonly bool $organizationRequired = false,
        // Fase 6.31: también un ambiente que no corresponde (PacEnvironmentMismatchException).
        private readonly ?PacConfigurationException $blockedBy = null,
    ) {}

    public function name(): string
    {
        return 'facturapi';
    }

    public function createInvoice(PacInvoiceRequest $request): PacInvoiceResult
    {
        $payload = $this->buildInvoicePayload($request);

        $response = $this->client()->post('/invoices', $payload);

        return $this->mapResponse($response);
    }

    /**
     * Fase 6.35: `GET /invoices/{id}/payment-summary?amount=` — lo que
     * Facturapi calcula para un documento relacionado de un REP (uuid,
     * serie, folio, parcialidad, saldo anterior, total e impuestos
     * prorrateados al monto). Sólo consulta; se compara con el cálculo local
     * antes de emitir (D3).
     *
     * @return array<string, mixed>
     */
    public function paymentSummary(string $invoiceExternalId, string $amount): array
    {
        $response = $this->client()->get("/invoices/{$invoiceExternalId}/payment-summary", ['amount' => $amount]);

        $this->assertSuccessful($response);

        $data = $response->json();

        if (! is_array($data) || ! isset($data['uuid'], $data['installment']) || ! array_key_exists('last_balance', $data)) {
            throw new PacUnexpectedResponseException(
                'La respuesta de payment-summary del PAC no contiene los campos esperados (uuid, installment, last_balance).',
                $response->status(),
            );
        }

        return $data;
    }

    /**
     * Fase 6.35: emite un CFDI de pago (REP, tipo P) con `POST /invoices`.
     * El payload lo arma FacturapiPaymentPayload; lleva `idempotency_key`,
     * así que se puede reintentar ante un fallo de conexión.
     *
     * @param  array<string, mixed>  $payload
     */
    public function createPaymentReceipt(array $payload): PacInvoiceResult
    {
        $response = $this->client()->post('/invoices', $payload);

        return $this->mapTestInvoiceResponse($response, 'createPaymentReceipt');
    }

    public function retrieveInvoice(string $externalId): PacInvoiceResult
    {
        $response = $this->client()->get("/invoices/{$externalId}");

        return $this->mapTestInvoiceResponse($response, 'retrieveInvoice');
    }

    /**
     * Endpoint oficial confirmado (docs.facturapi.io/api/, Fase 6.2.2):
     * `GET /invoices` (relativo a baseUrl, que ya incluye `/v2`) con el
     * query param `external_id` (coincidencia exacta). La respuesta trae
     * paginación (`page`, `total_pages`, `total_results`, `data`) — esa
     * envoltura se normaliza aquí y nunca sale de este adaptador:
     * `findInvoiceByExternalId()` solo devuelve `PacInvoiceResult|null`.
     *
     * El PAC no garantiza unicidad de `external_id`: 0 resultados ->
     * null; exactamente 1 -> se mapea; más de 1 -> se lanza
     * PacAmbiguousInvoiceMatchException en vez de elegir uno en
     * silencio.
     */
    public function findInvoiceByExternalId(string $externalId): ?PacInvoiceResult
    {
        $response = $this->client()->get('/invoices', ['external_id' => $externalId]);

        $this->assertSuccessful($response);

        $body = $response->json();

        if (! is_array($body) || ! isset($body['data']) || ! is_array($body['data'])) {
            throw new PacUnexpectedResponseException(
                'La respuesta de búsqueda del PAC no contiene el campo de listado esperado (data).',
                $response->status(),
            );
        }

        $matches = $body['data'];
        $totalResults = isset($body['total_results']) ? (int) $body['total_results'] : count($matches);

        if ($totalResults === 0 || $matches === []) {
            return null;
        }

        if ($totalResults > 1 || count($matches) > 1) {
            throw new PacAmbiguousInvoiceMatchException($externalId, max($totalResults, count($matches)));
        }

        $only = $matches[0];

        if (! is_array($only)) {
            throw new PacUnexpectedResponseException(
                'La respuesta de búsqueda del PAC no contiene un objeto de factura válido en data[0].',
                $response->status(),
            );
        }

        // Fase 6.31: la reconciliación usa este resultado; debe ser del ambiente.
        $this->assertLivemode($only, 'findInvoiceByExternalId', $response->status(), toleratedMissingInTest: true);

        return $this->mapInvoiceArray($only);
    }

    /**
     * Fase 6.28: `GET /invoices?series=…&folio_number=…` (ambos filtros
     * documentados como coincidencia exacta). Se usa antes de mandar un
     * folio porque Facturapi no documenta que rechace duplicados. Cada
     * elemento pasa por la misma verificación de organización que el resto.
     *
     * @return list<array{id: string, external_id: ?string, status: ?string}>
     */
    public function findInvoicesBySeriesFolio(string $series, int $folioNumber): array
    {
        $response = $this->client()->get('/invoices', ['series' => $series, 'folio_number' => $folioNumber]);

        $this->assertSuccessful($response);

        $body = $response->json();

        if (! is_array($body) || ! isset($body['data']) || ! is_array($body['data'])) {
            throw new PacUnexpectedResponseException(
                'La respuesta de búsqueda por folio del PAC no contiene el campo de listado esperado (data).',
                $response->status(),
            );
        }

        $found = [];

        foreach ($body['data'] as $invoice) {
            if (! is_array($invoice) || ! isset($invoice['id'])) {
                throw new PacUnexpectedResponseException(
                    'La respuesta de búsqueda por folio del PAC contiene un elemento sin id.',
                    $response->status(),
                );
            }

            $this->assertSameOrganization($invoice, $response->status());
            // Fase 6.31: un comprobante de otro ambiente no cuenta para el folio.
            $this->assertLivemode($invoice, 'findInvoicesBySeriesFolio', $response->status(), toleratedMissingInTest: true);

            $found[] = [
                'id' => (string) $invoice['id'],
                'external_id' => isset($invoice['external_id']) && is_string($invoice['external_id']) ? $invoice['external_id'] : null,
                'status' => isset($invoice['status']) && is_string($invoice['status']) ? $invoice['status'] : null,
            ];
        }

        return $found;
    }

    /**
     * `POST /invoices` con `status: "draft"` (Fase 6.2.4) — Facturapi no
     * documenta `dry_run`; este es su mecanismo real de prevalidación:
     * crea un recurso REAL y persistente (nunca timbrado). Operación
     * deliberadamente distinta de `createInvoice()` — nunca un booleano
     * agregado a ese método.
     */
    public function createDraftInvoice(PacInvoiceRequest $request): PacInvoiceDraftResult
    {
        $payload = $this->buildDraftInvoicePayload($request);

        $response = $this->client()->post('/invoices', $payload);

        return $this->mapDraftResponse($response, 'createDraftInvoice');
    }

    public function retrieveDraftInvoice(string $externalId): PacInvoiceDraftResult
    {
        $response = $this->client()->get("/invoices/{$externalId}");

        return $this->mapDraftResponse($response, 'retrieveDraftInvoice');
    }

    /**
     * `PUT /invoices/{invoice_id}` (Fase 6.2.7) — actualiza (reemplaza el
     * payload de) un borrador YA EXISTENTE con el snapshot fiscal actual.
     * Confirmado contra docs.facturapi.io/api/ (ver reporte de entrega de
     * esta fase): solo es posible editar una Invoice con `status:
     * "draft"`; si el body incluye `status`, el único valor permitido
     * sigue siendo `"draft"` — exactamente lo que ya produce
     * `buildDraftInvoicePayload()`, reutilizado aquí sin duplicar la
     * construcción del payload.
     *
     * Nunca crea un recurso nuevo: usa el MISMO `$externalId` en la URL
     * y exige que la respuesta confirme ese mismo `id` — cualquier
     * discrepancia detiene la operación con
     * `PacUnexpectedResponseException` en vez de persistir en silencio
     * un posible recurso equivocado.
     */
    public function updateDraftInvoice(string $externalId, PacInvoiceRequest $request): PacInvoiceDraftResult
    {
        $payload = $this->buildDraftInvoicePayload($request);

        $response = $this->client()->put("/invoices/{$externalId}", $payload);

        $result = $this->mapDraftResponse($response, 'updateDraftInvoice');

        if ($result->externalId !== $externalId) {
            throw new PacUnexpectedResponseException(sprintf(
                'updateDraftInvoice devolvió un id remoto (%s) distinto del borrador que se pidió actualizar (%s); no se persiste.',
                $result->externalId,
                $externalId,
            ), $response->status());
        }

        return $result;
    }

    /**
     * `POST /invoices/{invoice_id}/stamp` (Fase 6.2.5) — timbra el
     * borrador ya existente identificado por `$externalId`; el recurso
     * SE TRANSFORMA en la factura timbrada, nunca se crea uno nuevo.
     * Deliberadamente NO se envía `async=true`: se prefiere la operación
     * síncrona para esta primera integración controlada (draft → stamp
     * → respuesta final en la misma llamada). El código sigue siendo
     * defensivo ante `status: "pending"` en la respuesta (ver
     * mapResponse()/StampPacDraftInvoiceService) por si Facturapi
     * decidiera procesarlo de forma asíncrona igualmente.
     *
     * Reutiliza `mapResponse()`/`mapInvoiceArray()` (misma forma de
     * Invoice que `createInvoice()`/`retrieveInvoice()`) — pero agrega
     * la verificación de `livemode === false` que esos métodos no
     * hacían: timbrar es la operación de mayor consecuencia de todo el
     * proyecto, y esta fase la protege igual que los borradores.
     */
    public function stampDraftInvoice(string $externalId): PacInvoiceResult
    {
        // Sin idempotency_key: nunca se reintenta (ver client()).
        $response = $this->client(retryOnConnectionFailure: false)->post("/invoices/{$externalId}/stamp");

        $this->assertSuccessful($response);

        $data = $response->json();

        if (! is_array($data) || ! isset($data['id'], $data['status'])) {
            throw new PacUnexpectedResponseException(
                'La respuesta del PAC (stampDraftInvoice) no contiene los campos mínimos esperados (id, status).',
                $response->status(),
            );
        }

        $this->assertLivemode($data, 'stampDraftInvoice', $response->status());

        return $this->mapInvoiceArray($data);
    }

    public function cancelInvoice(
        string $externalId,
        string $motive,
        ?string $substitutionUuid = null,
    ): PacInvoiceResult {
        // Contrato oficial: DELETE /invoices/{invoice_id} con `motive` y
        // `substitution` como query parameters, nunca como body JSON.
        $query = ['motive' => $motive];

        if ($substitutionUuid !== null) {
            $query['substitution'] = $substitutionUuid;
        }

        // Sin idempotency_key: nunca se reintenta (ver client()).
        $response = $this->client(retryOnConnectionFailure: false)
            ->withQueryParameters($query)
            ->delete("/invoices/{$externalId}");

        return $this->mapTestInvoiceResponse($response, 'cancelInvoice');
    }

    /**
     * `GET /invoices/{invoice_id}/pdf` / `GET /invoices/{invoice_id}/xml`
     * (Fase 6.3) — confirmados contra el SDK oficial de Facturapi (código
     * fuente de `facturapi-php`/`facturapi-node`, y el propio test suite
     * del SDK PHP, que mockea exactamente estas rutas) tras encontrar que
     * la página de referencia renderizada de docs.facturapi.io/api/ solo
     * enumeraba un endpoint genérico `/invoices/{id}/download` sin
     * detallar las rutas por formato — ver el reporte de entrega de esta
     * fase para el detalle completo de la investigación y la
     * justificación de confiar en el SDK oficial como fuente. `$response
     * ->body()` devuelve los bytes crudos de la respuesta sin ninguna
     * transformación — nunca se reserializa ni se reinterpreta el
     * contenido aquí; esa responsabilidad (validar que "parezca"
     * XML/PDF, verificar el UUID, hashear) vive en
     * DownloadInvoiceArtifactsService, que es quien conoce la semántica
     * de negocio de "un archivo fiscal válido".
     */
    /**
     * Fase 6.27: organización a la que pertenece la llave
     * (GET /organizations/me). No es parte de PacProvider: es propio de
     * Facturapi y sólo lo usan el vínculo inicial y billing:pac-check.
     * Lectura segura de repetir; pasa por el mismo guard que el resto.
     */
    public function currentOrganization(): FacturapiOrganizationSnapshot
    {
        $response = $this->client()->get('/organizations/me');

        $this->assertSuccessful($response);

        $data = $this->safeJsonObject($response);

        return FacturapiOrganizationSnapshot::fromResponse($data);
    }

    /**
     * Fase 6.30: POST /invoices/{id}/email con `{"email": [...]}`. Nunca
     * con el cuerpo vacío (Facturapi usaría el correo que tenga guardado del
     * cliente) ni con más de 10 direcciones (límite documentado). Sin
     * reintentos: el envío no tiene llave de idempotencia y repetirlo tras un
     * timeout podría duplicar el correo. `ok: false` es un rechazo.
     *
     * @param  list<string>  $recipients
     */
    public function sendInvoiceEmail(string $externalId, array $recipients): void
    {
        $recipients = array_values($recipients);

        if ($recipients === [] || count($recipients) > self::MAX_EMAIL_RECIPIENTS) {
            throw new InvalidArgumentException('El envío por correo necesita entre 1 y '.self::MAX_EMAIL_RECIPIENTS.' destinatarios.');
        }

        $response = $this->client(retryOnConnectionFailure: false)->post("/invoices/{$externalId}/email", ['email' => $recipients]);
        $this->assertSuccessful($response);

        if ($this->safeJsonObject($response)['ok'] ?? null) {
            return;
        }

        throw new PacEmailNotSentException;
    }

    public function downloadPdf(string $externalId): string
    {
        $response = $this->client()->get("/invoices/{$externalId}/pdf");
        $this->assertSuccessful($response);

        return $response->body();
    }

    public function downloadXml(string $externalId): string
    {
        $response = $this->client()->get("/invoices/{$externalId}/xml");
        $this->assertSuccessful($response);

        return $response->body();
    }

    /**
     * Endpoints oficiales Facturapi (Fase 6.6):
     * GET /invoices/{invoice_id}/cancellation_receipt/{xml|pdf}.
     * Devuelve los bytes exactos; la validacion y Storage pertenecen al
     * servicio de artifacts, nunca al adaptador HTTP.
     */
    public function downloadCancellationReceiptXml(string $externalId): string
    {
        $response = $this->client()->get("/invoices/{$externalId}/cancellation_receipt/xml");
        $this->assertSuccessful($response);

        return $response->body();
    }

    public function downloadCancellationReceiptPdf(string $externalId): string
    {
        $response = $this->client()->get("/invoices/{$externalId}/cancellation_receipt/pdf");
        $this->assertSuccessful($response);

        return $response->body();
    }

    /**
     * Construye el payload de timbrado únicamente a partir del snapshot
     * ya congelado en la Invoice y sus InvoiceItems — nunca de datos en
     * vivo de `Client`/`Product` (que pudieron cambiar desde que se
     * facturó). No envía nada: el envío ocurre en createInvoice().
     *
     * Estructura auditada contra docs.facturapi.io/api/ en Fase 6.2.1
     * (ver reporte de entrega para el detalle de las diferencias vs. la
     * forma original de Fase 6.1): `use` va al nivel raíz (no dentro de
     * `customer`), `items[]` es `{quantity, discount, product: {...}}`
     * (no un objeto plano), y no existe ningún campo `totals` en el
     * contrato oficial — Facturapi calcula los totales a partir de
     * `items`, así que nunca se envían. Fase 6.28: `series` y
     * `folio_number` SÍ se envían, derivados de `Invoice::folio`
     * ("FAC-00000019" → "FAC" y 19, ver InvoiceFolio); antes se omitían
     * y Facturapi asignaba su propio consecutivo (serie "F").
     *
     * `payment_form` (SAT c_FormaPago, string de 2 caracteres,
     * OBLIGATORIO en el contrato oficial) va al nivel raíz — Fase 6.2.2
     * agregó el snapshot correspondiente en Invoice (`payment_form`,
     * copiado de `Company.default_payment_form` durante la conversión,
     * ver SaleToInvoiceConverter).
     *
     * `payment_method` (SAT c_MetodoPago, enum "PUE"|"PPD") SÍ está
     * documentado en el mismo endpoint, pero es OPCIONAL — Facturapi
     * aplica su propio default "PUE" si se omite. Por eso solo se
     * incluye cuando el snapshot lo trae (no null); si es null, se omite
     * del payload por completo — nunca se envía un valor inventado
     * localmente, se deja que el default sea el que Facturapi ya
     * documenta y aplica de su lado.
     *
     * Fase 6.2.3: este método YA NO valida completitud del snapshot
     * (antes `assertSnapshotIsComplete()`, vivía aquí) — ese concepto se
     * centralizó en `InvoicePacReadinessService`, que IssueInvoiceService/
     * CreatePacDraftInvoiceService invocan ANTES de llamar a este
     * Provider (arquitectura preferida: Servicio → readiness →
     * PacProvider). Este adaptador confía en que el llamador ya validó;
     * se concentra únicamente en traducir el snapshot al payload de
     * Facturapi.
     *
     * Fase 6.2.4: se extrajo a `buildBasePayload()` (idéntica para
     * `createInvoice()` y `createDraftInvoice()`) — el único payload que
     * difiere entre emisión real y borrador es el campo `status`
     * (ausente vs. `"draft"`), ver `buildDraftInvoicePayload()`.
     *
     * Corrección puntual (post 6.2.5): la primera llamada real contra
     * Facturapi TEST reveló que `items[].product.sku` se enviaba como
     * `null` cuando `InvoiceItem::product_no_identificacion` no tenía
     * snapshot — Facturapi rechaza esto ("tipo inválido"), porque `sku`
     * es un campo OPCIONAL con tipo `string`: opcional significa que la
     * *clave* puede omitirse, nunca que acepte `null`. Se aplicó el mismo
     * criterio a los sub-campos opcionales de `customer.address`
     * (`street`/`exterior`/`interior`/`neighborhood`/`city`/
     * `municipality`/`state`/`country` — columnas `nullable()` en
     * `client_*` no cubiertas por `InvoicePacReadinessService`, a
     * diferencia de `zip`/`client_codigo_postal`, que sí es obligatorio y
     * siempre se envía). Ver `nullableStringOrOmit()`.
     *
     * @return array<string, mixed>
     */
    private function buildInvoicePayload(PacInvoiceRequest $request): array
    {
        return $this->buildBasePayload($request);
    }

    /**
     * Idéntico a buildInvoicePayload() salvo por `status: "draft"`
     * (Fase 6.2.4) — el único campo que distingue "crear un borrador"
     * de "emitir de verdad" en el contrato oficial de Facturapi.
     * Deliberadamente NO se envía `address` (la documentación oficial
     * confirma que es opcional y, si se omite, Facturapi usa el
     * domicilio de la organización) ni ningún total calculado
     * localmente. `series`/`folio_number` van en la base (Fase 6.28), así
     * que el PUT de un borrador existente también los corrige.
     *
     * @return array<string, mixed>
     */
    private function buildDraftInvoicePayload(PacInvoiceRequest $request): array
    {
        return array_merge($this->buildBasePayload($request), ['status' => 'draft']);
    }

    /**
     * Fase 6.34: `product.taxes[]` del concepto, desde invoice_item_taxes.
     *
     * - `type`: ISR, IVA o IEPS (c_Impuesto 001, 002, 003).
     * - `rate`: la tasa o cuota; 0 si es exento (Facturapi exige `rate`).
     * - `factor`: sólo si no es Tasa (su default). Exento evita que Facturapi
     *   lo emita como tasa 0 % (Fase 6.26); Cuota para IEPS por cuota.
     * - `withholding: true` sólo en retenciones (default false).
     * - `ieps_mode`: en IEPS trasladado (sum_before_taxes, D1).
     *
     * Una factura anterior a la 6.34 sin filas usa su snapshot de un solo
     * impuesto (tax_code, tax_rate_value, tax_factor_type).
     *
     * @return list<array<string, mixed>>
     */
    private function itemTaxes(InvoiceItem $item): array
    {
        if ($item->taxes->isEmpty()) {
            return $item->tax_code !== null ? [array_merge([
                'type' => self::TAX_CODE_NAMES[$item->tax_code],
                'rate' => (float) $item->tax_rate_value,
            ], $item->tax_factor_type === TaxFactorType::Exento->value ? ['factor' => 'Exento'] : [])] : [];
        }

        return $item->taxes->map(fn (InvoiceItemTax $tax): array => array_merge(
            [
                'type' => self::TAX_CODE_NAMES[$tax->tax],
                'rate' => $tax->rate === null ? 0.0 : (float) $tax->rate,
            ],
            $tax->factor !== TaxFactorType::Tasa ? ['factor' => ucfirst($tax->factor->value)] : [],
            $tax->kind === TaxType::Retencion ? ['withholding' => true] : [],
            $tax->tax === '003' && $tax->kind === TaxType::Traslado ? ['ieps_mode' => $tax->ieps_mode ?? 'sum_before_taxes'] : [],
        ))->values()->all();
    }

    /**
     * @return array<string, mixed>
     */
    private function buildBasePayload(PacInvoiceRequest $request): array
    {
        $invoice = $request->invoice;
        $invoice->loadMissing('items');

        // Fase 6.28: nunca se omite (Facturapi asignaría otro folio). El
        // readiness ya lo rechazó; esto sólo protege a un llamador que no
        // pasó por él, antes de cualquier HTTP.
        $folio = InvoiceFolio::parse($invoice->folio)
            ?? throw new InvoiceFiscalSnapshotIncompleteException((int) $invoice->id, ['folio (INVOICE_FOLIO_INVALID)']);

        $payload = [
            'customer' => [
                'legal_name' => $invoice->client_name,
                'tax_id' => $invoice->client_rfc,
                'tax_system' => $invoice->client_regimen_fiscal,
                'address' => array_filter([
                    'street' => $this->nullableStringOrOmit($invoice->client_calle),
                    'exterior' => $this->nullableStringOrOmit($invoice->client_no_exterior),
                    'interior' => $this->nullableStringOrOmit($invoice->client_no_interior),
                    'neighborhood' => $this->nullableStringOrOmit($invoice->client_colonia),
                    'city' => $this->nullableStringOrOmit($invoice->client_localidad),
                    'municipality' => $this->nullableStringOrOmit($invoice->client_municipio),
                    // Único sub-campo obligatorio (ver
                    // InvoicePacReadinessService) — siempre presente,
                    // nunca sujeto al filtro de opcionales.
                    'zip' => (string) $invoice->client_codigo_postal,
                    'state' => $this->nullableStringOrOmit($invoice->client_estado),
                    'country' => $this->nullableStringOrOmit($invoice->client_pais),
                ], fn (?string $value): bool => $value !== null),
            ],
            'items' => $invoice->items->map(fn (InvoiceItem $item): array => [
                'quantity' => (float) $item->quantity,
                'discount' => (float) $item->discount,
                'product' => array_filter([
                    'description' => $item->description,
                    'product_key' => $item->product_clave_producto,
                    'price' => (float) $item->unit_price,
                    'unit_key' => $item->product_clave_unidad,
                    'taxability' => $item->product_objeto_imp,
                    'sku' => $this->nullableStringOrOmit($item->product_no_identificacion),
                    // Corrección puntual (post 6.2.5): la primera llamada
                    // real a Facturapi TEST reveló `tax_included: true` en
                    // el draft creado — ese es el DEFAULT que Facturapi
                    // aplica cuando esta clave se omite, y descuadra el
                    // total (interpreta `price` como precio CON IVA
                    // incluido). `InvoiceItem::unit_price` es, en todo
                    // este ERP (ver SaleCalculator/InvoiceCalculator),
                    // siempre precio ANTES de impuestos — se envía
                    // `false` explícitamente, nunca se deja el default de
                    // Facturapi ni se recalcula `price` para compensar.
                    'tax_included' => false,
                    // Fase 6.34: varios impuestos por concepto, desde el
                    // snapshot invoice_item_taxes (ver itemTaxes()).
                    'taxes' => $this->itemTaxes($item),
                ], fn (mixed $value): bool => $value !== null),
            ])->all(),
            'use' => $invoice->client_uso_cfdi,
            'payment_form' => $invoice->payment_form,
            'currency' => $invoice->currency,
            'series' => $folio->series,
            'folio_number' => $folio->number,
            'external_id' => $request->externalId,
            'idempotency_key' => $request->idempotencyKey,
        ];

        if ($invoice->payment_method !== null) {
            $payload['payment_method'] = $invoice->payment_method;
        }

        return $payload;
    }

    /**
     * Un campo opcional del payload Facturapi con tipo `string`: si el
     * snapshot trae `null` o cadena vacía, la CLAVE se omite del arreglo
     * (vía `array_filter` en el llamador) — nunca se envía `null` en su
     * lugar, que Facturapi rechaza como tipo inválido para un campo que
     * documenta como `string`.
     */
    private function nullableStringOrOmit(?string $value): ?string
    {
        return $value === null || $value === '' ? null : $value;
    }

    /**
     * Política de reintentos (Fase 6.19):
     *
     * - Consultas/descargas (GET) y escrituras con `idempotency_key`
     *   (crear/actualizar borrador, createInvoice): un reintento ante
     *   ConnectionException; repetirlas no duplica efectos.
     * - Escrituras SIN llave (POST /stamp, DELETE de cancelación): nunca
     *   se reintentan. Un timeout de lectura no distingue "no llegó" de
     *   "llegó y se procesó"; la ConnectionException se propaga y el
     *   servicio la clasifica como ambigua (reconciliation_required).
     */
    private function client(bool $retryOnConnectionFailure = true): PendingRequest
    {
        // Fase 6.19: toda petición (escritura, consulta o descarga) pasa
        // por aquí; si la llave no corresponde al modo configurado se
        // aborta antes de construir el request — el PAC nunca recibe nada.
        // Fase 6.27: construido por FacturapiProviderResolver exige además
        // la organización de la empresa (pac_organization_missing).
        (new PacCredentialGuard($this->environment, $this->apiKey, $this->organizationRequired, $this->organizationId))->assertConfigured();

        // Fase 6.27: una factura de otra organización (o archivada) se rechaza
        // con un error claro en vez del 404 ambiguo que daría Facturapi.
        if ($this->blockedBy !== null) {
            throw $this->blockedBy;
        }

        // Fase 6.20: sin una zona válida no se puede interpretar
        // `stamp.date`; se rechaza antes de la red, nunca después de timbrar.
        if (! FacturapiDates::isValidTimezone($this->stampTimezone)) {
            throw new PacConfigurationException('stamp_timezone_invalid');
        }

        // FACTURAPI_SIMULATE: misma petición, sin llave y sin red.
        if (PacSetupSimulation::facturapi()) {
            return FacturapiSimulator::request($this->baseUrl, $this->organizationId ?? PacSetupSimulation::ORGANIZATION_PREFIX.'local');
        }

        $request = Http::baseUrl($this->baseUrl)
            ->withToken((string) $this->apiKey)
            ->acceptJson()
            ->asJson()
            ->connectTimeout($this->connectTimeout)
            ->timeout($this->timeout);

        if (! $retryOnConnectionFailure) {
            return $request;
        }

        return $request->retry(2, 200, function (\Throwable $exception): bool {
            // Nunca una respuesta HTTP ya recibida (4xx/5xx): sólo fallos de
            // conexión, y sólo en operaciones seguras de repetir.
            return $exception instanceof ConnectionException;
        }, throw: false);
        // throw:false es obligatorio aquí: por defecto, retry() lanza su
        // propia RequestException genérica cuando la respuesta final no
        // es exitosa, sin pasar por assertSuccessful() — eso reemplazaría
        // el mapeo fino a PacValidationException/PacAuthenticationException/
        // etc. por una excepción genérica de Guzzle/Laravel.
    }

    /**
     * Mapeo auditado contra docs.facturapi.io/api/ en Fase 6.2.1: la
     * respuesta real de Facturapi NO trae un campo plano `stamped_at`
     * (supuesto sin verificar de Fase 6.1) — la fecha de timbrado vive
     * anidada en `stamp.date`. `id`/`status`/`uuid`/`cancellation_status`
     * sí están confirmados como campos de nivel raíz.
     */
    private function mapResponse(Response $response): PacInvoiceResult
    {
        $this->assertSuccessful($response);

        $data = $response->json();

        if (! is_array($data) || ! isset($data['id'], $data['status'])) {
            throw new PacUnexpectedResponseException(
                'La respuesta del PAC no contiene los campos mínimos esperados (id, status).',
                $response->status(),
            );
        }

        // Fase 6.31: también la emisión directa (legacy) verifica el ambiente.
        $this->assertLivemode($data, 'createInvoice', $response->status(), toleratedMissingInTest: true);

        return $this->mapInvoiceArray($data);
    }

    /**
     * Mapea respuestas de operaciones que este proyecto permite únicamente
     * contra Facturapi TEST. `livemode` es obligatorio en el objeto Invoice
     * oficial; nunca se asume false cuando falta o tiene un tipo inesperado.
     */
    private function mapTestInvoiceResponse(Response $response, string $context): PacInvoiceResult
    {
        $this->assertSuccessful($response);

        $data = $response->json();

        if (! is_array($data) || ! isset($data['id'], $data['status'])) {
            throw new PacUnexpectedResponseException(
                "La respuesta del PAC ({$context}) no contiene los campos mínimos esperados (id, status).",
                $response->status(),
            );
        }

        $this->assertLivemode($data, $context, $response->status());

        return $this->mapInvoiceArray($data);
    }

    /**
     * Núcleo del mapeo compartido por `mapResponse()` (una sola factura,
     * ej. createInvoice()/retrieveInvoice()) y `findInvoiceByExternalId()`
     * (un elemento de `data[]` en el listado) — mismo shape de objeto
     * Invoice documentado en ambos casos. La fecha de timbrado vive
     * anidada en `stamp.date`, no en un `stamped_at` plano, y llega sin
     * offset en hora del centro de México (Fase 6.20, ver FacturapiDates).
     *
     * @param  array<string, mixed>  $data
     */
    private function mapInvoiceArray(array $data): PacInvoiceResult
    {
        $this->assertSameOrganization($data);

        $stamp = isset($data['stamp']) && is_array($data['stamp']) ? $data['stamp'] : null;

        return new PacInvoiceResult(
            externalId: (string) $data['id'],
            status: (string) $data['status'],
            uuid: isset($data['uuid']) ? (string) $data['uuid'] : null,
            stampedAt: isset($stamp['date'])
                ? FacturapiDates::stampDate((string) $stamp['date'], (string) $this->stampTimezone)
                : null,
            cancellationStatus: isset($data['cancellation_status']) ? (string) $data['cancellation_status'] : null,
            rawResponse: $data,
        );
    }

    /**
     * Estados aceptados al recuperar/crear un borrador. Fase 6.2.4: solo
     * "draft". Fase 6.2.5 relajó esto — `retrieveDraftInvoice()` puede
     * legítimamente encontrar un recurso que YA transicionó a "pending"
     * o "valid" (si ya se timbró, por esta integración o por fuera de
     * ella); StampPacDraftInvoiceService necesita poder distinguir esos
     * casos ANTES de decidir si timbra, no recibir un error genérico.
     * Cualquier otro valor no reconocido sigue bloqueando.
     */
    private const ACCEPTED_INVOICE_STATUSES = ['draft', 'pending', 'valid', 'canceled'];

    /**
     * Mapeo de un borrador — nunca reutiliza mapResponse()/
     * mapInvoiceArray() (Fase 6.2.4/6.2.5: forma normalizada distinta,
     * ver PacInvoiceDraftResult). Valida `livemode === false` ANTES de
     * construir el DTO — si llega `livemode: true`, se detiene con
     * PacUnexpectedEnvironmentException sin persistir nada como si fuera
     * un recurso TEST válido. `is_ready_to_stamp` solo se exige cuando
     * `status === "draft"` (única condición documentada en la que el
     * campo tiene sentido) — para cualquier otro status puede estar
     * ausente sin que eso sea un error.
     */
    private function mapDraftResponse(Response $response, string $context): PacInvoiceDraftResult
    {
        $this->assertSuccessful($response);

        $data = $response->json();

        if (! is_array($data) || ! isset($data['id'])) {
            throw new PacUnexpectedResponseException(
                "La respuesta del PAC ({$context}) no contiene el campo mínimo esperado (id).",
                $response->status(),
            );
        }

        $this->assertLivemode($data, $context, $response->status());

        $this->assertSameOrganization($data, $response->status());

        $status = $data['status'] ?? null;

        if (! is_string($status) || ! in_array($status, self::ACCEPTED_INVOICE_STATUSES, true)) {
            $receivedStatus = isset($data['status']) ? (string) $data['status'] : 'null';

            throw new PacUnexpectedResponseException(
                "La respuesta del PAC ({$context}) trae un status no reconocido: '{$receivedStatus}'.",
                $response->status(),
            );
        }

        $isReadyToStamp = null;

        if ($status === 'draft') {
            if (! isset($data['is_ready_to_stamp']) || ! is_bool($data['is_ready_to_stamp'])) {
                throw new PacUnexpectedResponseException(
                    "La respuesta del PAC ({$context}) no contiene el campo is_ready_to_stamp para un borrador.",
                    $response->status(),
                );
            }

            $isReadyToStamp = (bool) $data['is_ready_to_stamp'];
        } elseif (isset($data['is_ready_to_stamp'])) {
            if (! is_bool($data['is_ready_to_stamp'])) {
                throw new PacUnexpectedResponseException(
                    "La respuesta del PAC ({$context}) trae is_ready_to_stamp con un tipo inválido.",
                    $response->status(),
                );
            }

            $isReadyToStamp = (bool) $data['is_ready_to_stamp'];
        }

        return new PacInvoiceDraftResult(
            externalId: (string) $data['id'],
            status: $status,
            isReadyToStamp: $isReadyToStamp,
            livemode: (bool) $data['livemode'],
            idempotencyKey: isset($data['idempotency_key']) ? (string) $data['idempotency_key'] : null,
            externalReference: isset($data['external_id']) ? (string) $data['external_id'] : null,
            createdAt: isset($data['created_at']) ? FacturapiDates::utcDate((string) $data['created_at']) : null,
            total: isset($data['total']) && is_numeric($data['total']) ? (float) $data['total'] : null,
            rawResponse: $data,
        );
    }

    /**
     * `body.code` de Facturapi que indican otra operación registrada sobre
     * el mismo recurso o la misma llave (docs.facturapi.io, "Error
     * handling"). Su HTTP status no está documentado.
     */
    private const IN_PROGRESS_CODES = [
        'stamping_in_progress',
        'invoice_cancellation_in_progress',
        'draft_update_in_progress',
        'idempotency_key_in_use',
    ];

    /**
     * Traduce la respuesta a la excepción correspondiente. El mensaje y
     * `pacCode` solo usan el cuerpo de la respuesta del PAC — nunca la
     * API key ni ninguna cabecera de la petición saliente.
     *
     * Fase 6.20: los códigos estables de Facturapi (`body.code`) se
     * evalúan ANTES que el HTTP status, que no está documentado por
     * código; un código desconocido conserva el mapeo por status.
     */
    private function assertSuccessful(Response $response): void
    {
        if ($response->successful()) {
            return;
        }

        $status = $response->status();
        $body = $this->safeJsonObject($response);
        $code = isset($body['code']) ? (string) $body['code'] : null;
        $message = isset($body['message']) ? (string) $body['message'] : "El PAC respondió con estado HTTP {$status}.";

        throw match (true) {
            $code === 'invoice_cancellation_receipt_unavailable' => new CancellationReceiptUnavailableException($message, $status, $code),
            $code === 'invoice_not_found' => new PacInvoiceNotFoundException($message, $status, $code),
            in_array($code, self::IN_PROGRESS_CODES, true) => new PacOperationInProgressException($message, $status, $code),
            $status === 401 || $status === 403 => new PacAuthenticationException($message, $status, $code),
            $status === 400 || $status === 422 => new PacValidationException($message, $status, $code),
            $status === 409 => new PacConflictException($message, $status, $code),
            $status === 429 => new PacRateLimitException($message, $status, $code),
            $status >= 500 && $status <= 599 => new PacUnavailableException($message, $status, $code),
            default => new PacUnexpectedResponseException($message, $status, $code),
        };
    }

    /**
     * Fase 6.27: la Invoice que devuelve el PAC trae `organization`. Si no es
     * la de la empresa, la llave guardada no corresponde a su organización:
     * se rechaza como respuesta inesperada (ambigua tras una escritura, igual
     * que cualquier respuesta que no se puede procesar de forma segura). Sin
     * el campo, o sin organización esperada (vínculo inicial), no se compara.
     *
     * @param  array<string, mixed>  $data
     */
    /**
     * Fase 6.31: `livemode` es obligatorio en el objeto Invoice y debe ser
     * el del ambiente con el que se opera (Test → false, Live → true).
     * Nunca se asume cuando falta o tiene otro tipo.
     *
     * `toleratedMissingInTest` sólo en los tres mapeos que hasta la 6.31 no
     * lo revisaban (emisión legacy y búsquedas por external_id y folio), y
     * sólo en el ambiente Test: ahí se tolera su AUSENCIA porque 55
     * respuestas simuladas anteriores a la 6.31 no lo traen. Un livemode
     * presente de otro ambiente se rechaza siempre, y en Live su ausencia
     * también.
     *
     * @param  array<string, mixed>  $data
     */
    private function assertLivemode(array $data, string $context, int $httpStatus, bool $toleratedMissingInTest = false): void
    {
        if ($toleratedMissingInTest && $this->environment === PacEnvironment::TEST && ! array_key_exists('livemode', $data)) {
            return;
        }

        if (! array_key_exists('livemode', $data) || ! is_bool($data['livemode'])) {
            throw new PacUnexpectedResponseException(
                "La respuesta del PAC ({$context}) no contiene el campo livemode.",
                $httpStatus,
            );
        }

        $expected = PacEnvironment::expectsLivemode($this->environment);

        if ($data['livemode'] !== $expected) {
            throw new PacUnexpectedEnvironmentException($context, (string) ($data['id'] ?? ''), $expected);
        }
    }

    private function assertSameOrganization(array $data, int $httpStatus = 200): void
    {
        $received = $data['organization'] ?? null;

        if (! $this->organizationRequired || blank($this->organizationId) || ! is_string($received) || $received === '') {
            return;
        }

        if ($received !== $this->organizationId) {
            throw new PacUnexpectedResponseException(
                "La respuesta del PAC pertenece a la organización {$received}, no a la de la empresa ({$this->organizationId}).",
                $httpStatus,
            );
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function safeJsonObject(Response $response): array
    {
        try {
            $json = $response->json();
        } catch (\Throwable) {
            return [];
        }

        return is_array($json) ? $json : [];
    }
}
