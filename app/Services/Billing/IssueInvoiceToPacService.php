<?php

namespace App\Services\Billing;

use App\Enums\InvoiceStatus;
use App\Exceptions\Billing\InvoiceNotReadyForPacException;
use App\Exceptions\Billing\PacReconciliationRequiredException;
use App\Exceptions\Billing\PacResourceCanceledException;
use App\Exceptions\Billing\PacUnexpectedResponseException;
use App\Exceptions\InvoiceCannotBeIssuedException;
use App\Exceptions\InvoiceDraftNotReadyToStampException;
use App\Exceptions\InvoiceIssuanceInProgressException;
use App\Models\Invoice;
use App\Models\Scopes\CompanyScope;
use App\Services\Bills\InvoiceBills;
use App\Support\Tenant\CurrentTenant;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Throwable;

/**
 * Orquesta la intención de negocio "Emitir CFDI" sobre servicios PAC
 * existentes. No conoce proveedores, payloads, HTTP, locks ni retries.
 */
class IssueInvoiceToPacService
{
    public function __construct(
        private readonly InvoicePacReadinessService $readiness,
        private readonly CreatePacDraftInvoiceService $createDraft,
        private readonly SyncPacDraftInvoiceService $syncDraft,
        private readonly UpdatePacDraftInvoiceService $updateDraft,
        private readonly StampPacDraftInvoiceService $stampDraft,
        private readonly ReconcileInvoiceWithPacService $reconcile,
        private readonly CfdiFolioAvailability $folioAvailability,
        private readonly InvoiceBills $bills,
    ) {}

    /**
     * @param  bool  $folioChecked  Fase 6.28: true cuando el llamador (el
     *                              orquestador) ya consultó el folio antes de
     *                              la transición ERP; evita repetir la consulta.
     * @param  bool  $draftPrepared  Fase 6.29: true cuando el orquestador ya
     *                               preparó el borrador (prepareDraftBeforeIssue);
     *                               no se vuelve a sincronizar aquí, porque el
     *                               timbrado siempre sincroniza antes de /stamp.
     */
    public function issue(Invoice $invoice, bool $folioChecked = false, bool $draftPrepared = false): Invoice
    {
        $current = $this->requireCurrentTenantInvoice($invoice);

        if ($this->isIssued($current)) {
            return $current;
        }

        $this->assertEligible($current);
        $this->assertNoActiveOrAmbiguousIssuance($current);
        $this->assertReady($current);

        // FAC-21: aparta el timbre del saldo de la empresa antes de la primera
        // llamada a Facturapi (la consulta de folio). BillingBlocked sale sin
        // tocar el PAC. La reserva se confirma antes de seguir.
        $this->bills->reserve($current);

        try {
            $issued = $this->issueReserved($current, $folioChecked, $draftPrepared);
        } catch (Throwable $error) {
            $this->settleBillAfterError($current, $error);

            throw $error;
        }

        $this->bills->sync($issued);

        return $issued;
    }

    private function issueReserved(Invoice $current, bool $folioChecked, bool $draftPrepared): Invoice
    {
        if (! $folioChecked) {
            $this->folioAvailability->assertAvailable($current);
        }

        try {
            $draft = match (true) {
                $current->pac_draft_external_id === null => $this->createDraft->createOrSync($current),
                $draftPrepared => $current,
                default => $this->syncDraft->sync($current),
            };

            return $this->advance($draft);
        } catch (Throwable $error) {
            $this->rethrowClassified($current, $error);
        }
    }

    /**
     * FAC-21: timbrada → stamped; ambigua (en proceso o en revisión) → el
     * timbre sigue apartado (pending) hasta que la conciliación lo resuelva;
     * cualquier otro error terminó con certeza sin CFDI → failed.
     */
    private function settleBillAfterError(Invoice $current, Throwable $error): void
    {
        $fresh = $this->requireCurrentTenantInvoice($current);

        if ($this->isIssued($fresh)) {
            $this->bills->sync($fresh);

            return;
        }

        $ambiguous = $error instanceof InvoiceIssuanceInProgressException
            || $error instanceof PacReconciliationRequiredException
            || $this->requiresReconciliation($fresh)
            || $fresh->pac_issue_status === 'pending'
            || $fresh->pac_status === 'pending'
            || $fresh->pac_draft_status === 'pending';

        if (! $ambiguous) {
            $this->bills->release($fresh);
        }
    }

    /**
     * Fase 6.29: prepara el borrador remoto ANTES de la transición ERP de
     * `ready` a `issued` (lo llama OrchestrateInvoiceIssuanceService). Lo
     * crea o sincroniza y, si Facturapi no lo da por listo para timbrar, lo
     * actualiza con el snapshot vigente; si sigue sin estar listo lanza
     * InvoiceDraftNotReadyToStampException y la factura queda en `ready`.
     *
     * Un borrador remoto pendiente o cancelado también se rechaza aquí, sin
     * transicionar. Uno ya timbrado (`valid`) se deja pasar: tras la
     * transición, issue() lo reconcilia. Las validaciones del SAT que sólo
     * ocurren al timbrar no se anticipan; para esas está "Regresar a lista".
     */
    public function prepareDraftBeforeIssue(Invoice $invoice): Invoice
    {
        $current = $this->requireCurrentTenantInvoice($invoice);

        if ($current->status !== InvoiceStatus::Ready || $this->isIssued($current)) {
            return $current;
        }

        $this->assertNoActiveOrAmbiguousIssuance($current);

        try {
            $draft = $current->pac_draft_external_id === null
                ? $this->createDraft->createOrSync($current)
                : $this->syncDraft->sync($current);

            if ($draft->pac_draft_status === 'draft' && $draft->pac_draft_ready_to_stamp !== true) {
                $draft = $this->updateDraft->update($draft);
            }

            return match ($draft->pac_draft_status) {
                'draft' => $draft->pac_draft_ready_to_stamp === true
                    ? $draft
                    : throw new InvoiceDraftNotReadyToStampException($draft),
                'pending' => throw new InvoiceIssuanceInProgressException($draft),
                'canceled' => throw new PacResourceCanceledException,
                default => $draft,
            };
        } catch (Throwable $error) {
            $this->rethrowClassified($current, $error);
        }
    }

    /**
     * Un fallo que dejó la factura en revisión se reporta como
     * PacReconciliationRequiredException; cualquier otro se propaga igual.
     */
    private function rethrowClassified(Invoice $current, Throwable $error): never
    {
        if ($error instanceof PacReconciliationRequiredException) {
            throw $error;
        }

        $fresh = $this->requireCurrentTenantInvoice($current);

        if ($this->requiresReconciliation($fresh)) {
            throw new PacReconciliationRequiredException($error);
        }

        throw $error;
    }

    private function advance(Invoice $invoice): Invoice
    {
        if ($this->isIssued($invoice)) {
            return $invoice;
        }

        return match ($invoice->pac_draft_status) {
            'valid' => $this->reconcileValid($invoice),
            'pending' => throw new InvoiceIssuanceInProgressException($invoice),
            'canceled' => throw new PacResourceCanceledException,
            'draft' => $this->prepareAndStamp($invoice),
            default => throw new PacUnexpectedResponseException(
                'El PAC devolvió un estado de borrador no reconocido durante la emisión.',
            ),
        };
    }

    private function prepareAndStamp(Invoice $draft): Invoice
    {
        $prepared = $draft;

        if ($draft->pac_draft_ready_to_stamp !== true) {
            $prepared = $this->updateDraft->update($draft);

            if ($this->isIssued($prepared)) {
                return $prepared;
            }

            if ($prepared->pac_draft_status === 'valid') {
                return $this->reconcileValid($prepared);
            }

            if ($prepared->pac_draft_status === 'pending') {
                throw new InvoiceIssuanceInProgressException($prepared);
            }

            if ($prepared->pac_draft_status === 'canceled') {
                throw new PacResourceCanceledException;
            }

            if ($prepared->pac_draft_status !== 'draft'
                || $prepared->pac_draft_ready_to_stamp !== true) {
                throw new InvoiceDraftNotReadyToStampException($prepared);
            }
        }

        $stamped = $this->stampDraft->stamp($prepared);

        if ($this->isIssued($stamped)) {
            return $stamped;
        }

        if ($this->requiresReconciliation($stamped)) {
            throw new PacReconciliationRequiredException;
        }

        if ($stamped->pac_issue_status === 'pending' || $stamped->pac_status === 'pending') {
            throw new InvoiceIssuanceInProgressException($stamped);
        }

        throw new PacUnexpectedResponseException(
            'El PAC no confirmó la emisión fiscal como válida.',
        );
    }

    private function reconcileValid(Invoice $invoice): Invoice
    {
        $reconciled = $this->reconcile->reconcile($invoice, throwOnFailure: true);

        if ($this->isIssued($reconciled)) {
            return $reconciled;
        }

        throw new PacReconciliationRequiredException;
    }

    private function assertEligible(Invoice $invoice): void
    {
        if ($invoice->status !== InvoiceStatus::Issued) {
            throw new InvoiceCannotBeIssuedException($invoice);
        }

        if ($invoice->pac_external_id !== null) {
            if ($invoice->pac_status === 'canceled') {
                throw new PacResourceCanceledException;
            }

            throw new PacReconciliationRequiredException;
        }
    }

    private function assertNoActiveOrAmbiguousIssuance(Invoice $invoice): void
    {
        if ($invoice->pac_issue_status === 'pending') {
            throw new InvoiceIssuanceInProgressException($invoice);
        }

        if ($this->requiresReconciliation($invoice)) {
            throw new PacReconciliationRequiredException;
        }
    }

    private function assertReady(Invoice $invoice): void
    {
        $result = $this->readiness->evaluate($invoice);

        if ($result['ready']) {
            return;
        }

        throw new InvoiceNotReadyForPacException(array_map(
            static fn (array $error): array => [
                'code' => $error['code'],
                'field' => $error['field'],
            ],
            $result['errors'],
        ));
    }

    private function isIssued(Invoice $invoice): bool
    {
        return $invoice->cfdi_uuid !== null
            || $invoice->pac_issue_status === 'succeeded';
    }

    private function requiresReconciliation(Invoice $invoice): bool
    {
        return $invoice->pac_reconciliation_required
            || $invoice->pac_issue_status === 'reconciliation_required';
    }

    private function requireCurrentTenantInvoice(Invoice $invoice): Invoice
    {
        $tenantId = app(CurrentTenant::class)->id();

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
}
