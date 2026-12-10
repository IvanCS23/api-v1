<?php

namespace App\Http\Requests\Concerns;

use App\Support\Billing\SalePaymentRules;
use App\Support\Sat\SatCatalog;
use Illuminate\Contracts\Validation\Validator as ValidatorContract;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Fase 6.25: forma y método de pago de la venta (ver SalePaymentRules).
 * La compatibilidad PPD ↔ 99 se evalúa sobre la combinación final: lo que
 * llega en el payload y, en una edición, lo que la venta ya tenía.
 *
 * Registro de clientes: un Client no guarda PPD. Responde 422 con
 * `code: CLIENT_PPD_NOT_AVAILABLE` además del error de payment_method.
 */
trait ValidatesSalePayment
{
    private bool $clientPpdBlocked = false;

    /** @return array<string, mixed> */
    protected function paymentRules(): array
    {
        return [
            // Fase 6.26: catálogo c_FormaPago completo (antes, cualquier par de
            // dígitos). El regex va primero porque `in` no compara estricto
            // ("003" == "03" en PHP).
            'payment_form' => ['nullable', 'string', 'regex:/^\d{2}$/', Rule::in(array_keys(SatCatalog::paymentForms()))],
            // Fase 6.28: métodos bloqueados (SalePaymentRules). Fase 6.35: PPD
            // ya se admite; la lista queda vacía.
            'payment_method' => array_values(array_filter([
                'nullable', 'string', Rule::in(SalePaymentRules::PAYMENT_METHODS),
                SalePaymentRules::UNAVAILABLE_METHODS === [] ? null : Rule::notIn(SalePaymentRules::UNAVAILABLE_METHODS),
            ])),
        ];
    }

    /** @return array<string, string> */
    protected function paymentMessages(): array
    {
        return [
            'payment_form.regex' => 'La forma de pago debe ser una clave de 2 dígitos del catálogo c_FormaPago del SAT.',
            'payment_form.in' => 'La forma de pago no existe en el catálogo c_FormaPago del SAT (por ejemplo 01, 03 o 99).',
            'payment_method.in' => 'El método de pago debe ser PUE o PPD.',
            'payment_method.not_in' => SalePaymentRules::PPD_NOT_AVAILABLE_MESSAGE,
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            if ($validator->errors()->hasAny(['payment_form', 'payment_method'])) {
                return;
            }

            [$currentForm, $currentMethod] = $this->currentPayment();
            $form = $this->exists('payment_form') ? $this->input('payment_form') : $currentForm;
            $method = $this->exists('payment_method') ? $this->input('payment_method') : $currentMethod;

            if (SalePaymentRules::clientPpdBlocked($method, $this->user('api'))) {
                $this->clientPpdBlocked = true;
                $validator->errors()->add('payment_method', SalePaymentRules::CLIENT_PPD_NOT_AVAILABLE_MESSAGE);

                return;
            }

            $violation = SalePaymentRules::violation($form, $method);

            if ($violation !== null) {
                $validator->errors()->add('payment_form', SalePaymentRules::message($violation));
            }
        });
    }

    protected function failedValidation(ValidatorContract $validator): void
    {
        if (! $this->clientPpdBlocked) {
            parent::failedValidation($validator);
        }

        throw new HttpResponseException(response()->json([
            'message' => SalePaymentRules::CLIENT_PPD_NOT_AVAILABLE_MESSAGE,
            'code' => SalePaymentRules::CLIENT_PPD_NOT_AVAILABLE,
            'errors' => $validator->errors()->toArray(),
        ], 422));
    }

    /**
     * Valores que la venta ya tenía (vacíos al crear).
     *
     * @return array{0: ?string, 1: ?string}
     */
    protected function currentPayment(): array
    {
        return [null, null];
    }
}
