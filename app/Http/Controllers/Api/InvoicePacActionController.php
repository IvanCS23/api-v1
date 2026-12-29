<?php

namespace App\Http\Controllers\Api;

use App\Enums\CfdiCancellationMotive;
use App\Http\Controllers\Concerns\RespondsWithStampBalance;
use App\Http\Controllers\Controller;
use App\Http\Requests\CancelInvoiceWithPacRequest;
use App\Http\Requests\IssueInvoiceWithPacRequest;
use App\Http\Resources\Billing\InvoiceBillingResource;
use App\Models\Invoice;
use App\Services\Billing\DownloadCancellationReceiptService;
use App\Services\Billing\DownloadInvoiceArtifactsService;
use App\Services\Billing\InvoiceWorkflow;
use App\Services\Billing\IssueInvoiceToPacService;
use App\Services\Billing\LoadInvoiceBillingSnapshotService;
use App\Support\Billing\InvoicePacActionExceptionResponder;
use App\Support\Billing\LegacyPacOperations;
use App\Support\Billing\PacCredentialGuard;
use App\Support\Billing\PacEnvironmentAccess;
use App\Support\Billing\PacOrganizationAccess;
use App\Support\Billing\PacSetupSimulation;
use Closure;
use Illuminate\Http\JsonResponse;
use Throwable;

class InvoicePacActionController extends Controller
{
    use RespondsWithStampBalance;

    public function __construct(
        private readonly InvoiceWorkflow $workflow,
        private readonly IssueInvoiceToPacService $issueInvoice,
        private readonly DownloadInvoiceArtifactsService $artifacts,
        private readonly DownloadCancellationReceiptService $receipts,
        private readonly LoadInvoiceBillingSnapshotService $snapshots,
        private readonly InvoicePacActionExceptionResponder $errors,
    ) {}

    public function issue(IssueInvoiceWithPacRequest $request, int $invoice): InvoiceBillingResource|JsonResponse
    {
        if (($rejected = $this->legacyRejection($invoice, 'issuePac')) !== null) {
            return $rejected;
        }

        $response = $this->perform($invoice, 'issuePac', function (Invoice $model): void {
            $this->issueInvoice->issue($model);
        });

        return $response instanceof InvoiceBillingResource
            ? $this->withStampBalance($response, Invoice::findOrFail($invoice), $request)
            : $response;
    }

    public function reconcile(int $invoice): InvoiceBillingResource|JsonResponse
    {
        return $this->perform($invoice, 'reconcilePac', function (Invoice $model): void {
            $this->workflow->reconcileWithPac($model, throwOnFailure: true);
        });
    }

    public function artifacts(int $invoice): InvoiceBillingResource|JsonResponse
    {
        return $this->perform($invoice, 'managePacArtifacts', function (Invoice $model): void {
            $this->artifacts->download($model);
        });
    }

    public function cancel(CancelInvoiceWithPacRequest $request, int $invoice): InvoiceBillingResource|JsonResponse
    {
        if (($rejected = $this->legacyRejection($invoice, 'cancelPac')) !== null) {
            return $rejected;
        }

        return $this->perform($invoice, 'cancelPac', function (Invoice $model) use ($request): void {
            $this->workflow->cancelWithPac(
                $model,
                CfdiCancellationMotive::from((string) $request->validated('motive')),
                $request->validated('substitution_uuid'),
            );
        });
    }

    public function cancellationReceipt(int $invoice): InvoiceBillingResource|JsonResponse
    {
        return $this->perform($invoice, 'managePacArtifacts', function (Invoice $model): void {
            $this->receipts->download($model);
        });
    }

    /** Fase 6.31: /pac/issue y /pac/cancel no se ofrecen a una factura en producción. */
    private function legacyRejection(int $invoice, string $ability): ?JsonResponse
    {
        $model = Invoice::findOrFail($invoice);
        $this->authorize($ability, $model);

        return LegacyPacOperations::rejectsInLive($model);
    }

    private function perform(int $invoice, string $ability, Closure $action): InvoiceBillingResource|JsonResponse
    {
        $model = Invoice::findOrFail($invoice);
        $this->authorize($ability, $model);

        try {
            // Alta simulada: ninguna operación llega a Facturapi.
            PacSetupSimulation::assertCompanyNotSimulated((int) $model->company_id, $model->pac_external_id ?: $model->pac_draft_external_id);
            // Fase 6.27: antes de que el servicio reserve nada.
            PacOrganizationAccess::assertAccessible($model);
            // Fase 6.31: ni una factura de otro ambiente del PAC. Una
            // configuración inválida (p. ej. el paro de emergencia) se
            // rechaza antes de que el servicio reserve o marque nada.
            PacEnvironmentAccess::assertAccessible($model);
            PacCredentialGuard::forInvoice($model)->assertConfigured();
            $action($model);
        } catch (Throwable $error) {
            $response = $this->errors->respond($error, $model, $ability);

            if ($response !== null) {
                return $response;
            }

            throw $error;
        }

        $fresh = Invoice::findOrFail($model->id);

        return new InvoiceBillingResource($this->snapshots->load($fresh));
    }
}
