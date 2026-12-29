<?php

namespace App\Support\Billing;

use App\Exceptions\Billing\CancellationMotiveUnavailableException;
use App\Exceptions\Billing\CancellationReceiptArtifactMissingException;
use App\Exceptions\Billing\CancellationReceiptIdentityMismatchException;
use App\Exceptions\Billing\CancellationReceiptStatusRejectedException;
use App\Exceptions\Billing\CancellationReceiptUnavailableException;
use App\Exceptions\Billing\CfdiArtifactMismatchException;
use App\Exceptions\Billing\CfdiArtifactMissingException;
use App\Exceptions\Billing\InvoiceBusinessCancellationIncompleteException;
use App\Exceptions\Billing\InvoiceEmailException;
use App\Exceptions\Billing\InvoiceLifecycleInconsistentException;
use App\Exceptions\Billing\InvoiceNotReadyForPacException;
use App\Exceptions\Billing\LegacyOperationUnavailableException;
use App\Exceptions\Billing\PacAmbiguousInvoiceMatchException;
use App\Exceptions\Billing\PacAuthenticationException;
use App\Exceptions\Billing\PacConfigurationException;
use App\Exceptions\Billing\PacConflictException;
use App\Exceptions\Billing\PacEmailNotSentException;
use App\Exceptions\Billing\PacEnvironmentMismatchException;
use App\Exceptions\Billing\PacFolioAlreadyUsedException;
use App\Exceptions\Billing\PacInvoiceNotFoundException;
use App\Exceptions\Billing\PacOperationInProgressException;
use App\Exceptions\Billing\PacOrganizationMismatchException;
use App\Exceptions\Billing\PacRateLimitException;
use App\Exceptions\Billing\PacReconciliationRequiredException;
use App\Exceptions\Billing\PacResourceCanceledException;
use App\Exceptions\Billing\PacSimulatedOrganizationException;
use App\Exceptions\Billing\PacUnavailableException;
use App\Exceptions\Billing\PacUnexpectedEnvironmentException;
use App\Exceptions\Billing\PacUnexpectedResponseException;
use App\Exceptions\Billing\PacValidationException;
use App\Exceptions\InvoiceAlreadyIssuedException;
use App\Exceptions\InvoiceCancellationInProgressException;
use App\Exceptions\InvoiceCannotBeCancelledException;
use App\Exceptions\InvoiceCannotBeIssuedException;
use App\Exceptions\InvoiceCannotBeRevertedException;
use App\Exceptions\InvoiceDraftNotReadyToStampException;
use App\Exceptions\InvoiceHasActivePaymentsException;
use App\Exceptions\InvoiceIssuanceInProgressException;
use App\Exceptions\InvoicePacTotalMismatchException;
use App\Models\Invoice;
use App\Services\Bills\Exceptions\BillingBlocked;
use App\Services\Bills\Exceptions\InvoiceAlreadyBilled;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\JsonResponse;
use RuntimeException;
use Throwable;

/** Traduce únicamente errores esperados a un contrato público estable. */
class InvoicePacActionExceptionResponder
{
    /**
     * @param  Invoice|null  $invoice  Fase 6.29: contexto del log de rechazos del guard.
     * @param  string|null  $action  Fase 6.29: operación solicitada (p. ej. issueBusiness).
     */
    public function respond(Throwable $error, ?Invoice $invoice = null, ?string $action = null): ?JsonResponse
    {
        PacGuardRejectionLog::record($error, [
            'company_id' => $invoice?->company_id,
            'invoice_id' => $invoice?->id,
            'action' => $action,
            'user_id' => auth('api')->id(),
        ]);

        // Fase 6.30: envío por correo; el código y el estado vienen de la excepción.
        if ($error instanceof InvoiceEmailException) {
            return response()->json(['message' => $error->getMessage(), 'code' => $error->errorCode], $error->status);
        }

        if ($error instanceof PacEmailNotSentException) {
            return response()->json(['message' => 'El proveedor fiscal no envió el correo. Revisa los destinatarios e intenta de nuevo.', 'code' => 'INVOICE_EMAIL_NOT_SENT'], 502);
        }

        // FAC-21: sin plan o sin facturas en el saldo de la empresa. No se llamó al PAC.
        if ($error instanceof BillingBlocked) {
            return response()->json([
                'code' => $error->errorCode(),
                'message' => $error->getMessage(),
                'stamp_balance' => $error->balance->toArray(),
            ], 403);
        }

        if ($error instanceof InvoiceAlreadyBilled) {
            return response()->json([
                'code' => 'invoice_already_billed',
                'message' => 'La factura ya consumió su timbre; revisa su estado antes de volver a emitir.',
            ], 409);
        }

        if ($error instanceof InvoiceNotReadyForPacException) {
            return response()->json([
                'message' => 'La factura no está lista para emisión fiscal.',
                'code' => 'INVOICE_NOT_READY_FOR_PAC',
                'errors' => $error->errors,
            ], 422);
        }

        [$status, $code, $message] = match (true) {
            $error instanceof InvoiceBusinessCancellationIncompleteException => [
                409,
                'INVOICE_CANCELLATION_NOT_COMPLETED',
                'La cancelación fiscal no fue aceptada; la factura ERP permanece activa.',
            ],
            $error instanceof InvoiceLifecycleInconsistentException => [
                409,
                'INVOICE_LIFECYCLE_INCONSISTENT',
                'Los estados ERP y fiscal requieren revisión antes de continuar.',
            ],
            $error instanceof CancellationReceiptStatusRejectedException => [
                409,
                CancellationReceiptStatusRejectedException::ERROR_CODE,
                'El acuse corresponde al CFDI, pero el SAT no reporta la solicitud como procesada (EstatusUUID distinto de 201 y 202). Requiere revisión.',
            ],
            $error instanceof CancellationReceiptIdentityMismatchException => [
                409,
                CancellationReceiptIdentityMismatchException::ERROR_CODE,
                'El acuse recibido no corresponde al CFDI solicitado.',
            ],
            $error instanceof CancellationReceiptUnavailableException => [
                409,
                'CANCELLATION_RECEIPT_UNAVAILABLE',
                'El acuse de cancelación todavía no está disponible.',
            ],
            $error instanceof CancellationReceiptArtifactMissingException => [
                409,
                'CANCELLATION_RECEIPT_INTEGRITY_FAILURE',
                'El acuse almacenado no supera la validación de integridad.',
            ],
            $error instanceof CfdiArtifactMissingException,
            $error instanceof CfdiArtifactMismatchException => [
                409,
                'CFDI_ARTIFACT_INTEGRITY_FAILURE',
                'Los artifacts CFDI no superan la validación de integridad.',
            ],
            // Fase 6.31.
            $error instanceof CancellationMotiveUnavailableException => [
                422,
                'CANCELLATION_MOTIVE_UNAVAILABLE',
                $error->environment === 'live'
                    ? 'En producción sólo se puede cancelar con los motivos 02 y 03.'
                    : 'El motivo 04 no está disponible: el sistema no emite facturas globales.',
            ],
            // Fase 6.35 (ajuste 4): antes que la regla general de cancelación.
            $error instanceof InvoiceHasActivePaymentsException => [
                409,
                InvoiceHasActivePaymentsException::CODE,
                'La factura tiene complementos de pago vigentes. Cancela primero esos complementos; mientras existan, el SAT la considera no cancelable.',
            ],
            $error instanceof InvoiceCannotBeCancelledException => [
                409,
                'INVOICE_CANNOT_BE_CANCELLED',
                'La factura no puede solicitar cancelación fiscal en su estado actual.',
            ],
            $error instanceof InvoiceCannotBeIssuedException => [
                409,
                'INVOICE_NOT_ELIGIBLE_FOR_PAC',
                'La factura debe estar emitida internamente antes de solicitar el CFDI.',
            ],
            $error instanceof InvoiceCannotBeRevertedException => [
                409,
                'INVOICE_CANNOT_BE_REVERTED',
                'La factura no puede regresar a "Lista para emitir": ya tiene CFDI, una operación fiscal en curso o su borrador remoto ya no es un borrador. Actualiza el estado y revisa el historial fiscal.',
            ],
            $error instanceof InvoiceAlreadyIssuedException => [
                409,
                'INVOICE_ALREADY_ISSUED',
                'La factura ya cuenta con una emisión fiscal.',
            ],
            $error instanceof InvoiceCancellationInProgressException => [
                409,
                'PAC_CANCELLATION_IN_PROGRESS',
                'La cancelación fiscal ya está en curso.',
            ],
            $error instanceof InvoiceIssuanceInProgressException => [
                409,
                'PAC_ISSUANCE_IN_PROGRESS',
                'La emisión fiscal ya está en curso.',
            ],
            // Fase 6.34: no se timbra con importes distintos a los locales.
            $error instanceof InvoicePacTotalMismatchException => [
                409,
                'PAC_TOTAL_MISMATCH',
                "El total del borrador en el PAC ({$error->remoteTotal}) no coincide con el de la factura ({$error->localTotal}). No se timbró; revisa los impuestos de los conceptos.",
            ],
            $error instanceof InvoiceDraftNotReadyToStampException => [
                409,
                'PAC_DRAFT_NOT_READY',
                'El borrador fiscal todavía no está listo para timbrarse.',
            ],
            $error instanceof PacFolioAlreadyUsedException => [
                409,
                'PAC_FOLIO_ALREADY_USED',
                "El folio {$error->cfdiFolio} ya está en otro comprobante de la organización de Facturapi. No se envió nada; revisa los comprobantes emitidos fuera del sistema antes de reintentar.",
            ],
            $error instanceof PacResourceCanceledException => [
                409,
                'PAC_RESOURCE_CANCELED',
                'El recurso fiscal remoto está cancelado y no puede timbrarse.',
            ],
            $error instanceof PacReconciliationRequiredException => [
                409,
                'PAC_RECONCILIATION_REQUIRED',
                'El estado de la emisión fiscal es ambiguo y debe reconciliarse antes de continuar.',
            ],
            // Fase 6.20: antes que PacConflictException, de la que hereda.
            $error instanceof PacOperationInProgressException => [
                409,
                'PAC_OPERATION_IN_PROGRESS',
                'El proveedor fiscal todavía procesa otra operación sobre este comprobante. Actualiza el estado antes de reintentar.',
            ],
            $error instanceof PacInvoiceNotFoundException => [
                409,
                'PAC_INVOICE_NOT_FOUND',
                'El comprobante no existe en el proveedor fiscal con la configuración actual.',
            ],
            $error instanceof PacValidationException => [
                422,
                'PAC_VALIDATION_FAILED',
                'El proveedor fiscal rechazó los datos de la operación.',
            ],
            // Alta simulada: antes que PacConfigurationException, de la que hereda.
            $error instanceof PacSimulatedOrganizationException => [
                409,
                PacSimulatedOrganizationException::CODE,
                $error->getMessage(),
            ],
            // Fase 6.27: antes que PacConfigurationException, de la que hereda.
            $error instanceof PacOrganizationMismatchException => [
                409,
                'PAC_ORGANIZATION_MISMATCH',
                'La factura pertenece a otra organización de Facturapi y la llave de esta empresa no tiene acceso a ella. No se contactó al proveedor fiscal.',
            ],
            // Fase 6.31.
            $error instanceof LegacyOperationUnavailableException => [
                409,
                LegacyPacOperations::CODE,
                'Esta operación histórica no está disponible para facturas en producción. Usa Emitir factura o Cancelar factura.',
            ],
            // Fase 6.31: también antes de PacConfigurationException.
            $error instanceof PacEnvironmentMismatchException => [
                409,
                'PAC_ENVIRONMENT_MISMATCH',
                'La factura se operó en otro ambiente del proveedor fiscal (pruebas o producción) que el de esta empresa. No se contactó al proveedor fiscal.',
            ],
            $error instanceof PacConfigurationException => [
                503,
                'PAC_CONFIGURATION_INVALID',
                'El proveedor fiscal no está configurado para operar.',
            ],
            $error instanceof PacAuthenticationException => [
                503,
                'PAC_AUTHENTICATION_FAILED',
                // Fase 6.20: no es transitorio; reintentar no lo resuelve.
                'El proveedor fiscal rechazó las credenciales configuradas. Un administrador debe revisar la llave del PAC.',
            ],
            $error instanceof PacRateLimitException => [
                429,
                'PAC_RATE_LIMITED',
                'El proveedor fiscal limitó temporalmente las solicitudes.',
            ],
            $error instanceof PacUnavailableException => [
                503,
                'PAC_UNAVAILABLE',
                'El proveedor fiscal no está disponible temporalmente.',
            ],
            $error instanceof ConnectionException => [
                503,
                'PAC_UNAVAILABLE',
                'El proveedor fiscal no está disponible temporalmente.',
            ],
            $error instanceof PacConflictException => [
                409,
                'PAC_CONFLICT',
                'La operación fiscal entra en conflicto con el estado remoto actual.',
            ],
            $error instanceof PacUnexpectedEnvironmentException => [
                502,
                'PAC_ENVIRONMENT_MISMATCH',
                'El proveedor fiscal respondió desde un entorno no permitido.',
            ],
            $error instanceof PacUnexpectedResponseException => [
                502,
                'PAC_UNEXPECTED_RESPONSE',
                'El proveedor fiscal devolvió una respuesta que no puede procesarse de forma segura.',
            ],
            $error instanceof PacAmbiguousInvoiceMatchException => [
                409,
                'PAC_AMBIGUOUS_INVOICE_MATCH',
                'La identidad fiscal remota es ambigua y requiere revisión.',
            ],
            $error::class === RuntimeException::class => [
                409,
                'PAC_ACTION_CONFLICT',
                'La acción fiscal no puede ejecutarse en el estado actual.',
            ],
            default => [null, null, null],
        };

        if ($status === null) {
            return null;
        }

        return response()->json([
            'message' => $message,
            'code' => $code,
        ], $status);
    }
}
