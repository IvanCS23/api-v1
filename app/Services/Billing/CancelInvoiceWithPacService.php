<?php

namespace App\Services\Billing;

use App\Contracts\Billing\PacProvider;
use App\Contracts\Billing\PacProviderResolver;
use App\Data\Billing\PacInvoiceResult;
use App\Enums\CfdiCancellationMotive;
use App\Enums\InvoicePacEventType;
use App\Exceptions\Billing\CancellationMotiveUnavailableException;
use App\Exceptions\Billing\PacAuthenticationException;
use App\Exceptions\Billing\PacException;
use App\Exceptions\Billing\PacInvoiceNotFoundException;
use App\Exceptions\Billing\PacRateLimitException;
use App\Exceptions\Billing\PacReconciliationRequiredException;
use App\Exceptions\Billing\PacUnexpectedResponseException;
use App\Exceptions\Billing\PacValidationException;
use App\Exceptions\InvoiceCancellationInProgressException;
use App\Exceptions\InvoiceCannotBeCancelledException;
use App\Models\Invoice;
use App\Models\Scopes\CompanyScope;
use App\Services\Bills\InvoiceBills;
use App\Support\Billing\PacEnvironment;
use App\Support\Billing\PacEnvironmentAccess;
use App\Support\Billing\PacSecretRedactor;
use App\Support\Tenant\CurrentTenant;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Solicita cancelación fiscal de un CFDI existente. Nunca modifica el estado
 * interno de Invoice, emite/timbra recursos ni elimina/descarga artifacts.
 */
class CancelInvoiceWithPacService
{
    private const CANCELLABLE_STATUSES = [null, 'none', 'rejected', 'expired'];

    /** Ciclo de vida de la solicitud local (Fase 6.19); no es cancellation_status. */
    public const REQUEST_IN_FLIGHT = 'in_flight';

    public const REQUEST_COMPLETED = 'completed';

    public const REQUEST_FAILED = 'failed';

    public const REQUEST_RECONCILIATION_REQUIRED = 'reconciliation_required';

    public function __construct(
        private readonly PacProviderResolver $pacProviders,
        private readonly InvoicePacAuditService $audit,
        private readonly InvoiceBills $bills,
    ) {}

    public function cancel(
        Invoice $invoice,
        CfdiCancellationMotive $motive,
        ?string $substitutionUuid = null,
    ): Invoice {
        $tenantId = app(CurrentTenant::class)->id();
        $current = $this->requireCurrentTenantInvoice($invoice, $tenantId);
        $this->assertMotiveAvailable($current, $motive);
        $substitutionUuid = $this->validatedSubstitutionUuid($current, $motive, $substitutionUuid);

        // Prevalidación rápida sin lock; la definitiva corre en reserve().
        $this->assertCancellable($current);
        $current = $this->reserve($current, $tenantId);

        $expectedExternalId = (string) $current->pac_external_id;
        $expectedUuid = (string) $current->cfdi_uuid;
        $initialPacStatus = $current->pac_status;
        $initialCancellationStatus = $current->cancellation_status;
        $startedAt = microtime(true);

        $this->audit->appendSafely($current, InvoicePacEventType::CancellationRequested, array_filter([
            'motive' => $motive->value,
            'substitution_uuid_hash' => $substitutionUuid !== null ? hash('sha256', $substitutionUuid) : null,
        ], static fn (mixed $value): bool => $value !== null));

        try {
            $result = $this->pacProvider($current)->cancelInvoice(
                $expectedExternalId,
                $motive->value,
                $substitutionUuid,
            );
        } catch (Throwable $e) {
            $this->recordFailure($current, $tenantId, $e, $this->isAmbiguous($e));
            $this->logResult($current, $motive, null, $startedAt, $e);

            if ($this->isAmbiguous($e)) {
                $this->auditReconciliationRequired($current, $motive, $e, $startedAt);
            }

            throw $e;
        }

        if ($exception = $this->identityException($current, $result)) {
            $this->recordFailure($current, $tenantId, $exception, true);
            $this->logResult($current, $motive, null, $startedAt, $exception);
            $this->auditReconciliationRequired($current, $motive, $exception, $startedAt);

            throw $exception;
        }

        try {
            $updated = DB::transaction(function () use (
                $current,
                $tenantId,
                $expectedExternalId,
                $expectedUuid,
                $initialPacStatus,
                $initialCancellationStatus,
                $result,
            ): Invoice {
                if (app(CurrentTenant::class)->id() !== $tenantId) {
                    throw (new ModelNotFoundException)->setModel(Invoice::class, [$current->getKey()]);
                }

                $locked = Invoice::withoutGlobalScope(CompanyScope::class)
                    ->whereKey($current->getKey())
                    ->where('company_id', $tenantId)
                    ->lockForUpdate()
                    ->firstOrFail();

                // La identidad o el estado cambió mientras el PAC respondía
                // (p. ej. una reconciliación). Se descarta la respuesta vieja
                // y se conserva al ganador; la solicitud sí terminó.
                if ($locked->pac_external_id !== $expectedExternalId
                    || strcasecmp((string) $locked->cfdi_uuid, $expectedUuid) !== 0
                    || $locked->pac_status !== $initialPacStatus
                    || $locked->cancellation_status !== $initialCancellationStatus) {
                    $locked->forceFill(['pac_cancel_request_status' => self::REQUEST_COMPLETED])->save();

                    return $locked;
                }

                if ($exception = $this->identityException($locked, $result)) {
                    $locked->forceFill([
                        'pac_reconciliation_required' => true,
                        'pac_last_error' => $this->sanitizeErrorMessage($exception),
                    ])->save();

                    throw $exception;
                }

                $locked->forceFill([
                    'pac_status' => $result->status,
                    'cancellation_status' => $result->cancellationStatus ?? $locked->cancellation_status,
                    'last_pac_sync_at' => now(),
                    'pac_response' => $result->rawResponse,
                    'pac_last_error' => null,
                    'pac_reconciliation_required' => $this->requiresReconciliation($result),
                    'pac_cancel_request_status' => self::REQUEST_COMPLETED,
                ])->save();

                return $locked;
            });
        } catch (Throwable $e) {
            $this->recordFailure($current, $tenantId, $e, true);
            $this->logResult($current, $motive, null, $startedAt, $e);
            $this->auditReconciliationRequired($current, $motive, $e, $startedAt);

            throw $e;
        }

        $this->logResult($updated, $motive, $result, $startedAt, null);

        $this->audit->appendSafely(
            $updated,
            $this->cancellationEventType($result),
            [
                'motive' => $motive->value,
                'elapsed_ms' => (int) round((microtime(true) - $startedAt) * 1000),
                'result_status' => $result->status,
                'cancellation_status' => $result->cancellationStatus,
            ],
        );

        // FAC-21: CFDI cancelado → el bill pasa a cancelled; el timbre NO se
        // regresa. Una cancelación pendiente del SAT la cierra la conciliación.
        $this->bills->sync($updated);

        return $updated;
    }

    private function assertCancellable(Invoice $invoice): void
    {
        if ($invoice->pac_external_id === null) {
            throw new InvoiceCannotBeCancelledException($invoice, 'falta pac_external_id');
        }

        if ($invoice->cfdi_uuid === null) {
            throw new InvoiceCannotBeCancelledException($invoice, 'falta cfdi_uuid');
        }

        if ($invoice->pac_status !== 'valid') {
            throw new InvoiceCannotBeCancelledException($invoice, 'pac_status debe ser valid');
        }

        if ($invoice->cancellation_status === 'accepted') {
            throw new InvoiceCannotBeCancelledException($invoice, 'la cancelación ya fue aceptada');
        }

        if (in_array($invoice->cancellation_status, ['pending', 'verifying'], true)) {
            throw new InvoiceCannotBeCancelledException(
                $invoice,
                'ya existe una cancelación en curso; usa reconciliación en vez de repetir la solicitud',
            );
        }

        if (! in_array($invoice->cancellation_status, self::CANCELLABLE_STATUSES, true)) {
            throw new InvoiceCannotBeCancelledException($invoice, 'cancellation_status no es compatible');
        }
    }

    /** Fase 6.31: antes de reservar; ver CfdiCancellationMotive::availableIn(). */
    private function assertMotiveAvailable(Invoice $invoice, CfdiCancellationMotive $motive): void
    {
        $environment = PacEnvironment::forInvoice($invoice);
        $available = CfdiCancellationMotive::availableIn($environment);

        if (! in_array($motive, $available, true)) {
            throw new CancellationMotiveUnavailableException($motive, $environment, array_map(fn (CfdiCancellationMotive $m): string => $m->value, $available));
        }
    }

    private function validatedSubstitutionUuid(
        Invoice $invoice,
        CfdiCancellationMotive $motive,
        ?string $substitutionUuid,
    ): ?string {
        if ($motive !== CfdiCancellationMotive::ErrorsWithRelation) {
            return null;
        }

        if ($substitutionUuid === null || trim($substitutionUuid) === '') {
            throw new InvoiceCannotBeCancelledException($invoice, 'el motivo 01 requiere UUID de sustitución');
        }

        if (! Str::isUuid($substitutionUuid)) {
            throw new InvoiceCannotBeCancelledException($invoice, 'el UUID de sustitución no tiene formato válido');
        }

        if ($invoice->cfdi_uuid !== null && strcasecmp($invoice->cfdi_uuid, $substitutionUuid) === 0) {
            throw new InvoiceCannotBeCancelledException($invoice, 'el UUID de sustitución no puede ser el CFDI actual');
        }

        return $substitutionUuid;
    }

    private function identityException(Invoice $invoice, PacInvoiceResult $result): ?PacUnexpectedResponseException
    {
        if ($result->externalId !== $invoice->pac_external_id) {
            return new PacUnexpectedResponseException(sprintf(
                'cancelInvoice devolvió un id remoto distinto para la factura [%d]; no se persiste la respuesta.',
                $invoice->id,
            ));
        }

        if ($result->uuid !== null
            && ($invoice->cfdi_uuid === null || strcasecmp($invoice->cfdi_uuid, $result->uuid) !== 0)) {
            return new PacUnexpectedResponseException(sprintf(
                'cancelInvoice devolvió un UUID distinto para la factura [%d]; no se modifica el UUID local.',
                $invoice->id,
            ));
        }

        // Fase 6.31: el livemode debe ser el del ambiente fijado en la factura.
        $expectedLivemode = PacEnvironment::expectsLivemode($invoice->pac_environment);
        $livemode = $result->rawResponse['livemode'] ?? null;

        if ($livemode !== $expectedLivemode) {
            return new PacUnexpectedResponseException(is_bool($livemode)
                ? sprintf('cancelInvoice devolvió livemode=%s para la factura [%d], de otro ambiente; no se persiste la respuesta.', $livemode ? 'true' : 'false', $invoice->id)
                : sprintf('cancelInvoice no confirmó livemode=%s para la factura [%d].', $expectedLivemode ? 'true' : 'false', $invoice->id));
        }

        return null;
    }

    private function requiresReconciliation(PacInvoiceResult $result): bool
    {
        return match ($result->cancellationStatus) {
            'accepted' => $result->status !== 'canceled',
            'pending', 'verifying' => true,
            'rejected', 'expired' => $result->status !== 'valid',
            default => true,
        };
    }

    private function isAmbiguous(Throwable $e): bool
    {
        return ! ($e instanceof PacValidationException
            || $e instanceof PacAuthenticationException
            || $e instanceof PacRateLimitException
            || $e instanceof PacInvoiceNotFoundException);
    }

    /**
     * Transacción corta: revalida bajo lockForUpdate y marca la solicitud
     * `in_flight` antes de tocar la red (mismo patrón que
     * StampPacDraftInvoiceService::reserve()). Una segunda ejecución
     * concurrente ve la reserva y no envía otro DELETE.
     */
    private function reserve(Invoice $invoice, int $tenantId): Invoice
    {
        return DB::transaction(function () use ($invoice, $tenantId): Invoice {
            $locked = Invoice::withoutGlobalScope(CompanyScope::class)
                ->whereKey($invoice->getKey())
                ->where('company_id', $tenantId)
                ->lockForUpdate()
                ->firstOrFail();

            if ($locked->pac_cancel_request_status === self::REQUEST_IN_FLIGHT) {
                throw new InvoiceCancellationInProgressException($locked);
            }

            if ($locked->pac_cancel_request_status === self::REQUEST_RECONCILIATION_REQUIRED) {
                throw new PacReconciliationRequiredException;
            }

            $this->assertCancellable($locked);

            // Fase 6.31: fija el ambiente con esta reserva (o rechaza uno ajeno).
            PacEnvironmentAccess::bind($locked);

            $locked->forceFill([
                'pac_cancel_request_status' => self::REQUEST_IN_FLIGHT,
                'pac_cancel_started_at' => now(),
                'pac_cancel_attempts' => (int) $locked->pac_cancel_attempts + 1,
            ])->save();

            return $locked;
        });
    }

    private function recordFailure(Invoice $invoice, int $tenantId, Throwable $e, bool $ambiguous): void
    {
        DB::transaction(function () use ($invoice, $tenantId, $e, $ambiguous): void {
            $locked = Invoice::withoutGlobalScope(CompanyScope::class)
                ->whereKey($invoice->getKey())
                ->where('company_id', $tenantId)
                ->lockForUpdate()
                ->firstOrFail();

            $requestStatus = $ambiguous ? self::REQUEST_RECONCILIATION_REQUIRED : self::REQUEST_FAILED;

            if ($locked->pac_external_id !== $invoice->pac_external_id
                || strcasecmp((string) $locked->cfdi_uuid, (string) $invoice->cfdi_uuid) !== 0) {
                // La identidad cambió: no se escribe el error sobre otra
                // identidad, pero la solicitud propia nunca queda in_flight.
                $locked->forceFill(['pac_cancel_request_status' => self::REQUEST_RECONCILIATION_REQUIRED])->save();

                return;
            }

            $attributes = [
                'pac_last_error' => $this->sanitizeErrorMessage($e),
                'pac_cancel_request_status' => $requestStatus,
            ];

            if ($ambiguous) {
                $attributes['pac_reconciliation_required'] = true;
            }

            $locked->forceFill($attributes)->save();
        });
    }

    private function requireCurrentTenantInvoice(Invoice $invoice, ?int $tenantId): Invoice
    {
        $fresh = $tenantId !== null
            ? Invoice::withoutGlobalScope(CompanyScope::class)
                ->whereKey($invoice->getKey())
                ->where('company_id', $tenantId)
                ->first()
            : null;

        if ($fresh === null) {
            throw (new ModelNotFoundException)->setModel(Invoice::class, [$invoice->getKey()]);
        }

        return $fresh;
    }

    private function logResult(
        Invoice $invoice,
        CfdiCancellationMotive $motive,
        ?PacInvoiceResult $result,
        float $startedAt,
        ?Throwable $e,
    ): void {
        Log::info('billing.invoice.pac_cancellation', array_filter([
            'invoice_id' => $invoice->id,
            'company_id' => $invoice->company_id,
            'pac_provider' => $invoice->pac_provider,
            'pac_external_id' => $this->maskIdentifier($invoice->pac_external_id),
            'motive' => $motive->value,
            'cancellation_status' => $result?->cancellationStatus,
            'pac_status' => $result?->status,
            'elapsed_ms' => (int) round((microtime(true) - $startedAt) * 1000),
            'pac_code' => $e instanceof PacException
                ? ($e->pacCode ?? (string) $e->httpStatus)
                : null,
        ], static fn ($value) => $value !== null));
    }

    private function maskIdentifier(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        return mb_substr($value, 0, 8).'…'.mb_substr($value, -4);
    }

    private function sanitizeErrorMessage(Throwable $e): string
    {
        $message = $e->getMessage();
        $message = PacSecretRedactor::redact($message);

        return mb_substr($message, 0, 500);
    }

    private function cancellationEventType(PacInvoiceResult $result): InvoicePacEventType
    {
        return match ($result->cancellationStatus) {
            'accepted' => InvoicePacEventType::CancellationAccepted,
            'pending', 'verifying' => InvoicePacEventType::CancellationPending,
            'rejected' => InvoicePacEventType::CancellationRejected,
            'expired' => InvoicePacEventType::CancellationExpired,
            default => InvoicePacEventType::ReconciliationRequired,
        };
    }

    private function auditReconciliationRequired(
        Invoice $invoice,
        CfdiCancellationMotive $motive,
        Throwable $error,
        float $startedAt,
    ): void {
        $this->audit->appendSafely(
            $invoice->fresh() ?? $invoice,
            InvoicePacEventType::ReconciliationRequired,
            [
                'motive' => $motive->value,
                'elapsed_ms' => (int) round((microtime(true) - $startedAt) * 1000),
                'reason' => $error::class,
            ],
            $error instanceof PacException ? ($error->pacCode ?? (string) $error->httpStatus) : null,
        );
    }

    /** Fase 6.27: el provider con la organización de la empresa de la factura. */
    private function pacProvider(Invoice $invoice): PacProvider
    {
        return $this->pacProviders->forInvoice($invoice);
    }
}
