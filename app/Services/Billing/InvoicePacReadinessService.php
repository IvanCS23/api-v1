<?php

namespace App\Services\Billing;

use App\Enums\CompanyPacSetupStatus;
use App\Enums\TaxType;
use App\Exceptions\Billing\InvoiceFiscalSnapshotIncompleteException;
use App\Models\Company;
use App\Models\FacturapiOrganization;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Services\Sat\SatFiscalValidator;
use App\Services\Taxes\TaxRuleValidator;
use App\Services\Taxes\TaxSpec;
use App\Support\Billing\InvoiceFolio;
use App\Support\Billing\PacSetupSimulation;
use App\Support\Billing\SalePaymentRules;
use Illuminate\Support\Collection;

/**
 * Centraliza el concepto "Invoice lista fiscalmente para el PAC" (Fase
 * 6.2.3) — antes disperso dentro de
 * `FacturapiProvider::assertSnapshotIsComplete()` (Fase 6.2.1/6.2.2).
 * Puramente de lectura: NO hace HTTP, no llama a ningún PacProvider, no
 * modifica la Invoice. Arquitectura preferida (ver reporte de entrega):
 *
 *   IssueInvoiceService → InvoicePacReadinessService → PacProvider
 *
 * FacturapiProvider ya NO valida nada de esto — se concentra únicamente
 * en traducir el snapshot ya validado al payload de Facturapi. Si algún
 * día se cambia de PAC, el nuevo adaptador reutiliza este mismo
 * servicio sin duplicar reglas.
 *
 * Códigos SAT c_Impuesto reconocidos (001 ISR, 002 IVA, 003 IEPS): deben
 * mantenerse en sincronía con `FacturapiProvider::TAX_CODE_NAMES` — ahí
 * vive la traducción al nombre que espera Facturapi (conocimiento
 * específico de ese PAC); aquí solo se valida que el código sea un
 * valor SAT real (conocimiento neutral de PAC).
 */
class InvoicePacReadinessService
{
    private const RECOGNIZED_SAT_TAX_CODES = ['001', '002', '003'];

    private const VALID_PAYMENT_METHODS = ['PUE', 'PPD'];

    public function __construct(
        private readonly CompanyBillingReadinessService $companyReadiness = new CompanyBillingReadinessService,
        private readonly SatFiscalValidator $satValidator = new SatFiscalValidator,
        private readonly TaxRuleValidator $taxRules = new TaxRuleValidator,
    ) {}

    /**
     * @return array{ready: bool, errors: array<int, array{code: string, field: string, message: string}>}
     */
    public function evaluate(Invoice $invoice): array
    {
        $errors = [];

        $invoice->loadMissing('items');

        $this->checkEmisor($invoice, $errors);
        $this->checkReceptor($invoice, $errors);
        $this->checkEmision($invoice, $errors);
        $this->checkItems($invoice->items, $errors);

        return [
            'ready' => $errors === [],
            'errors' => $errors,
        ];
    }

    /**
     * Conveniencia para IssueInvoiceService: evalúa y, si no está lista,
     * lanza InvoiceFiscalSnapshotIncompleteException (mismo tipo que ya
     * usaban y esperaban las pruebas de Fase 6.2.1/6.2.2 — no se cambia
     * su forma, solo de dónde se lanza).
     */
    public function assertReady(Invoice $invoice): void
    {
        $result = $this->evaluate($invoice);

        if (! $result['ready']) {
            $missing = array_map(
                fn (array $error): string => "{$error['field']} ({$error['code']}): {$error['message']}",
                $result['errors'],
            );

            throw new InvoiceFiscalSnapshotIncompleteException($invoice->id, $missing);
        }
    }

    /**
     * Fase 6.27b: el emisor es la empresa de la factura; Facturapi timbra
     * con los datos de su organización, así que deben coincidir.
     *
     * @param  array<int, array{code: string, field: string, message: string}>  $errors
     */
    private function checkEmisor(Invoice $invoice, array &$errors): void
    {
        $company = Company::query()->find($invoice->company_id);

        if ($company === null) {
            return;
        }

        $organization = FacturapiOrganization::query()->where('company_id', $company->id)->first();

        array_push($errors, ...$this->companyReadiness->issuerErrors($company, $organization));

        // Registro de clientes: mientras el alta automática no termine
        // (incluido PUT /legal), la organización puede conservar el nombre
        // único de creación; no se emite hasta que quede ready. Con
        // FACTURAPI_SIMULATE no hay organización que esperar.
        if (! PacSetupSimulation::facturapi() && $company->pac_setup_status !== null && $company->pac_setup_status !== CompanyPacSetupStatus::Ready) {
            $errors[] = $this->error('COMPANY_PAC_SETUP_NOT_READY', 'company', 'Tu organización de facturación todavía no está lista. Espera a que termine el alta (o reinténtala) antes de emitir.');
        }

        if ($this->satValidator->genericClientPostalCodeMismatch($invoice->client_rfc, $invoice->client_codigo_postal, $company->postal_code)) {
            $errors[] = $this->error('CLIENT_GENERIC_POSTAL_CODE_MISMATCH', 'client_codigo_postal', "Con un RFC genérico el código postal del cliente debe ser el lugar de expedición ({$company->postal_code}).");
        }
    }

    /**
     * @param  array<int, array{code: string, field: string, message: string}>  $errors
     */
    private function checkReceptor(Invoice $invoice, array &$errors): void
    {
        if (blank($invoice->client_name)) {
            $errors[] = $this->error('INVOICE_CLIENT_NAME_MISSING', 'client_name', 'Falta client_name (customer.legal_name).');
        }
        if (blank($invoice->client_rfc)) {
            $errors[] = $this->error('INVOICE_CLIENT_RFC_MISSING', 'client_rfc', 'Falta client_rfc (customer.tax_id).');
        }
        if (blank($invoice->client_regimen_fiscal)) {
            $errors[] = $this->error('INVOICE_CLIENT_FISCAL_REGIME_MISSING', 'client_regimen_fiscal', 'Falta client_regimen_fiscal (customer.tax_system).');
        }
        if (blank($invoice->client_uso_cfdi)) {
            $errors[] = $this->error('INVOICE_CLIENT_CFDI_USE_MISSING', 'client_uso_cfdi', 'Falta client_uso_cfdi (use).');
        }
        if (blank($invoice->client_codigo_postal)) {
            $errors[] = $this->error('INVOICE_CLIENT_POSTAL_CODE_MISSING', 'client_codigo_postal', 'Falta client_codigo_postal (customer.address.zip).');
        }
    }

    /**
     * @param  array<int, array{code: string, field: string, message: string}>  $errors
     */
    private function checkEmision(Invoice $invoice, array &$errors): void
    {
        if (blank($invoice->payment_form)) {
            $errors[] = $this->error('INVOICE_PAYMENT_FORM_MISSING', 'payment_form', 'Falta payment_form (SAT c_FormaPago), requerido por Facturapi.');
        } elseif (! preg_match('/^\d{2}$/', (string) $invoice->payment_form)) {
            $errors[] = $this->error('INVOICE_PAYMENT_FORM_INVALID_FORMAT', 'payment_form', "payment_form tiene formato inválido ('{$invoice->payment_form}'); se esperan exactamente 2 dígitos numéricos.");
        }

        if ($invoice->payment_method !== null && ! in_array($invoice->payment_method, self::VALID_PAYMENT_METHODS, true)) {
            $errors[] = $this->error('INVOICE_PAYMENT_METHOD_INVALID', 'payment_method', "payment_method tiene un valor inválido ('{$invoice->payment_method}'); debe ser 'PUE' o 'PPD' cuando se envía.");
        } elseif (! SalePaymentRules::isMethodAvailable($invoice->payment_method)) {
            // Fase 6.28: sin complemento de pago no se timbra un CFDI PPD.
            $errors[] = $this->error('INVOICE_PPD_NOT_AVAILABLE', 'payment_method', SalePaymentRules::PPD_NOT_AVAILABLE_MESSAGE);
        } elseif (SalePaymentRules::clientPpdBlocked($invoice->payment_method)) {
            // Registro de clientes: el Client no timbra PPD hasta tener el REP.
            $errors[] = $this->error(SalePaymentRules::CLIENT_PPD_NOT_AVAILABLE, 'payment_method', SalePaymentRules::CLIENT_PPD_NOT_AVAILABLE_MESSAGE);
        }

        // Fase 6.28: el CFDI lleva la serie y el folio del ERP; sin ellos
        // Facturapi asignaría otro folio y el CFDI no correspondería.
        if (InvoiceFolio::parse($invoice->folio) === null) {
            $errors[] = $this->error('INVOICE_FOLIO_INVALID', 'folio', "El folio '{$invoice->folio}' no tiene el formato ".InvoiceFolio::PREFIX.'######## del que se toman la serie y el folio del CFDI.');
        }

        if (blank($invoice->currency) || ! preg_match('/^[A-Z]{3}$/', (string) $invoice->currency)) {
            $errors[] = $this->error('INVOICE_INVALID_CURRENCY', 'currency', 'La factura no tiene una moneda válida (código de 3 letras).');
        }

        if ($invoice->items->isEmpty()) {
            $errors[] = $this->error('INVOICE_NO_ITEMS', 'items', 'La factura no tiene líneas.');
        }
    }

    /**
     * @param  Collection<int, InvoiceItem>  $items
     * @param  array<int, array{code: string, field: string, message: string}>  $errors
     */
    private function checkItems(Collection $items, array &$errors): void
    {
        foreach ($items as $item) {
            $prefix = "items[{$item->id}]";

            if (blank($item->description)) {
                $errors[] = $this->error('INVOICE_ITEM_DESCRIPTION_MISSING', "{$prefix}.description", 'Falta description en la línea.');
            }
            if ((float) $item->quantity <= 0) {
                $errors[] = $this->error('INVOICE_ITEM_INVALID_QUANTITY', "{$prefix}.quantity", 'La línea tiene una cantidad inválida (debe ser mayor a 0).');
            }
            if ((float) $item->unit_price < 0) {
                $errors[] = $this->error('INVOICE_ITEM_INVALID_UNIT_PRICE', "{$prefix}.unit_price", 'La línea tiene un precio unitario inválido (no puede ser negativo).');
            }
            if (blank($item->product_clave_producto)) {
                $errors[] = $this->error('INVOICE_ITEM_PRODUCT_KEY_MISSING', "{$prefix}.product_clave_producto", 'Falta product_clave_producto (product.product_key).');
            }
            if (blank($item->product_clave_unidad)) {
                $errors[] = $this->error('INVOICE_ITEM_UNIT_KEY_MISSING', "{$prefix}.product_clave_unidad", 'Falta product_clave_unidad (product.unit_key).');
            }
            if (blank($item->product_objeto_imp)) {
                $errors[] = $this->error('INVOICE_ITEM_TAX_OBJECT_MISSING', "{$prefix}.product_objeto_imp", 'Falta product_objeto_imp (product.taxability).');
            } elseif (in_array((string) $item->product_objeto_imp, SatFiscalValidator::TAX_OBJECTS_UNSUPPORTED, true)) {
                // Fase 6.34: 05, 06 y 08 no se envían al PAC hasta validarlos.
                $errors[] = $this->error('INVOICE_ITEM_TAX_OBJECT_UNSUPPORTED', "{$prefix}.product_objeto_imp", sprintf(SatFiscalValidator::TAX_OBJECT_UNSUPPORTED_MESSAGE, $item->product_objeto_imp));
            }

            if ($item->tax_code !== null && ! in_array((string) $item->tax_code, self::RECOGNIZED_SAT_TAX_CODES, true)) {
                $errors[] = $this->error('INVOICE_ITEM_TAX_CODE_UNRECOGNIZED', "{$prefix}.tax_code", "Código SAT c_Impuesto no reconocido: '{$item->tax_code}'.");
            }

            // Fase 6.34: las retenciones ya se envían (`withholding`); se
            // validan los impuestos del concepto con las reglas del SAT (el
            // snapshot invoice_item_taxes, o el de un solo impuesto anterior).
            foreach ($this->taxRules->issues($this->itemTaxSpecs($item)) as $issue) {
                $errors[] = $this->error('INVOICE_ITEM_TAX_INVALID', "{$prefix}.{$issue['field']}", $issue['message']);
            }
        }
    }

    /**
     * @return list<TaxSpec>
     */
    private function itemTaxSpecs(InvoiceItem $item): array
    {
        if ($item->taxes->isNotEmpty()) {
            return TaxSpec::fromModels($item->taxes);
        }

        if ($item->tax_code === null || $item->tax_type === null || $item->tax_factor_type === null
            || ! in_array((string) $item->tax_code, self::RECOGNIZED_SAT_TAX_CODES, true)) {
            return [];
        }

        return [TaxSpec::fromArray([
            'tax' => (string) $item->tax_code,
            'kind' => TaxType::from($item->tax_type),
            'factor' => (string) $item->tax_factor_type,
            'rate' => $item->tax_rate_value,
        ])];
    }

    /**
     * @return array{code: string, field: string, message: string}
     */
    private function error(string $code, string $field, string $message): array
    {
        return ['code' => $code, 'field' => $field, 'message' => $message];
    }
}
