<?php

namespace App\Services\Bills;

use App\Models\Bill;
use App\Models\Invoice;
use App\Services\Bills\Data\BillReservation;
use App\Services\Bills\Data\StampBalance;
use App\Services\Bills\Exceptions\BillingBlocked;
use App\Support\Billing\PacEnvironment;
use Illuminate\Support\Facades\Log;

/**
 * Conecta el timbrado de una Invoice (servicios PAC) con el saldo de la
 * empresa (BillService). Es el único que lee campos PAC de la factura para
 * decidir el estado del bill.
 *
 * - assertCanIssue(): rechaza sin apartar, antes de cualquier llamada al PAC.
 * - reserve():        aparta (o reutiliza) el timbre; confirmado antes del PAC.
 * - release():        el intento terminó con certeza sin timbrar → failed.
 * - sync():           lleva el bill al estado fiscal confirmado de la factura
 *                     (timbrada → stamped; el PAC confirma que no se timbró →
 *                     failed; CFDI cancelado → cancelled). Idempotente.
 *
 * Un resultado ambiguo (en proceso, requiere conciliación) deja el bill en
 * pending: no se libera hasta que la conciliación lo resuelva.
 */
class InvoiceBills
{
    public function __construct(private readonly BillService $bills) {}

    /**
     * config('bills.enforce') no se lee de .env: siempre true fuera de las
     * pruebas. Tests\TestCase lo apaga para las pruebas que no son de saldo.
     */
    public function enforced(): bool
    {
        return (bool) config('bills.enforce', true);
    }

    /**
     * @throws BillingBlocked
     */
    public function assertCanIssue(Invoice $invoice): void
    {
        if ($this->enforced()) {
            // Registro de clientes: la prueba sólo cuenta para facturas Test.
            $this->bills->assertCanBill((int) $invoice->company_id, (int) $invoice->id, PacEnvironment::forInvoice($invoice));
        }
    }

    /**
     * @throws BillingBlocked
     */
    public function reserve(Invoice $invoice): ?BillReservation
    {
        if (! $this->enforced()) {
            return null;
        }

        $actor = auth('api')->id();

        return $this->bills->reserve((int) $invoice->company_id, (int) $invoice->id, $actor === null ? null : (int) $actor, PacEnvironment::forInvoice($invoice));
    }

    public function release(Invoice $invoice): void
    {
        $pending = $this->bills->pendingFor((int) $invoice->id);

        if ($pending !== null) {
            $this->bills->markFailed($pending);
        }
    }

    public function sync(Invoice $invoice): void
    {
        $invoiceId = (int) $invoice->id;
        $pending = $this->bills->pendingFor($invoiceId);

        if ($invoice->cfdi_uuid !== null) {
            if ($pending !== null) {
                $this->bills->markStamped(
                    $pending,
                    $invoice->cfdi_uuid,
                    $invoice->cfdi_xml_path,
                    $invoice->cfdi_xml_path === null ? null : basename($invoice->cfdi_xml_path),
                );
            } elseif ($this->enforced() && ! Bill::query()->where('invoice_id', $invoiceId)->whereNotNull('cfdi')->exists()) {
                // Timbrada sin reserva (p. ej. por un comando de pruebas o un
                // intento que se liberó y el PAC timbró después): no se cuenta.
                Log::warning('bills.stamped_without_reservation', [
                    'invoice_id' => $invoiceId,
                    'company_id' => $invoice->company_id,
                ]);
            }
        } elseif ($pending !== null && $this->pacConfirmsNotStamped($invoice)) {
            $this->bills->markFailed($pending);
        }

        if ($invoice->cfdi_uuid !== null && $invoice->pac_status === 'canceled') {
            $stamped = $this->bills->stampedFor($invoiceId);

            if ($stamped !== null) {
                $this->bills->markCancelled($stamped);
            }
        }
    }

    public function balanceFor(Invoice $invoice): StampBalance
    {
        return $this->bills->balanceFor((int) $invoice->company_id, PacEnvironment::forInvoice($invoice));
    }

    /**
     * pac_status solo se escribe con la respuesta del PAC: "draft" (el
     * borrador sigue sin timbrar) o "canceled" sin UUID (se canceló el
     * borrador) confirman que no hubo CFDI.
     */
    private function pacConfirmsNotStamped(Invoice $invoice): bool
    {
        return $invoice->pac_status === 'draft'
            || ($invoice->pac_status === 'canceled' && $invoice->cfdi_uuid === null);
    }
}
