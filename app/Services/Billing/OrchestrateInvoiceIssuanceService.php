<?php

namespace App\Services\Billing;

use App\Enums\InvoiceStatus;
use App\Exceptions\Billing\InvoiceLifecycleInconsistentException;
use App\Exceptions\Billing\InvoiceNotReadyForPacException;
use App\Exceptions\Billing\PacReconciliationRequiredException;
use App\Exceptions\InvoiceIssuanceInProgressException;
use App\Models\Invoice;
use App\Models\Scopes\CompanyScope;
use App\Services\Bills\InvoiceBills;
use App\Support\Billing\PacCredentialGuard;
use App\Support\Billing\PacEnvironmentAccess;
use App\Support\Billing\PacOrganizationAccess;
use App\Support\Tenant\CurrentTenant;
use Illuminate\Database\Eloquent\ModelNotFoundException;

/**
 * Operación empresarial única "Emitir factura". Prevalida mientras la
 * Invoice aún es Ready, confirma la transición ERP en un lock corto y
 * delega toda preparación/idempotencia/timbrado a la orquestación 6.11.
 */
class OrchestrateInvoiceIssuanceService
{
    public function __construct(
        private readonly InvoiceWorkflow $workflow,
        private readonly InvoicePacReadinessService $readiness,
        private readonly IssueInvoiceToPacService $pacIssuance,
        private readonly InvoiceBusinessCapabilitiesService $capabilities,
        private readonly CfdiFolioAvailability $folioAvailability,
        private readonly InvoiceBills $bills,
    ) {}

    public function issue(Invoice $invoice): Invoice
    {
        $current = $this->requireCurrentTenantInvoice($invoice);

        if ($this->capabilities->isSuccessfulIssue($current)) {
            return $current;
        }

        if ($current->pac_issue_status === 'pending') {
            throw new InvoiceIssuanceInProgressException($current);
        }

        if ($this->capabilities->requiresReview($current)) {
            throw new PacReconciliationRequiredException;
        }

        if (! $this->capabilities->canIssueByState($current)) {
            throw new InvoiceLifecycleInconsistentException('La combinación ERP/PAC no permite emitir la factura de forma segura.');
        }

        if ($current->status === InvoiceStatus::Ready) {
            $this->assertReady($current);
        }

        // Fase 6.19: una configuración PAC inválida se rechaza antes de la
        // transición ERP ready -> issued, no después.
        // Fase 6.31: con el ambiente de la factura (el de la empresa si aún no tiene reserva).
        PacCredentialGuard::forInvoice($current)->assertConfigured();
        // Fase 6.27: una factura de otra organización se rechaza antes de transicionar.
        PacOrganizationAccess::assertAccessible($current);
        // Fase 6.31: ni una factura de otro ambiente del PAC.
        PacEnvironmentAccess::assertAccessible($current);
        // FAC-21: sin plan o sin facturas se rechaza aquí, antes de la primera
        // llamada a Facturapi (folio, borrador) y de la transición ERP. El
        // timbre se aparta después, en IssueInvoiceToPacService::issue().
        $this->bills->assertCanIssue($current);
        // Fase 6.28: un folio ya usado en la organización se rechaza antes de
        // transicionar: la factura sigue en `ready`, sin cambios.
        $this->folioAvailability->assertAvailable($current);
        // Fase 6.29: el borrador remoto debe estar listo para timbrar antes de
        // transicionar; si no, la factura sigue en `ready` (PAC_DRAFT_NOT_READY).
        $draftPrepared = $current->status === InvoiceStatus::Ready;

        if ($draftPrepared) {
            $this->pacIssuance->prepareDraftBeforeIssue($current);
        }

        $issued = $this->workflow->prepareForOrchestratedIssue($current);
        $result = $this->pacIssuance->issue($issued, folioChecked: true, draftPrepared: $draftPrepared);

        if ($this->capabilities->isSuccessfulIssue($result)) {
            return $result;
        }

        if ($this->capabilities->requiresReview($result)) {
            throw new PacReconciliationRequiredException;
        }

        if ($result->pac_issue_status === 'pending' || $result->pac_status === 'pending') {
            throw new InvoiceIssuanceInProgressException($result);
        }

        throw new InvoiceLifecycleInconsistentException('La emisión no terminó en un estado ERP/PAC confirmado.');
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

    private function requireCurrentTenantInvoice(Invoice $invoice): Invoice
    {
        $tenantId = app(CurrentTenant::class)->id();
        $current = $tenantId !== null
            ? Invoice::withoutGlobalScope(CompanyScope::class)
                ->whereKey($invoice->getKey())
                ->where('company_id', $tenantId)
                ->first()
            : null;

        if ($current === null) {
            throw (new ModelNotFoundException)->setModel(Invoice::class, [$invoice->getKey()]);
        }

        return $current;
    }
}
