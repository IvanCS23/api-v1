<?php

namespace App\Http\Requests\Registration;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Registro de clientes — POST /api/register/social. El correo no viene en
 * la petición: sale del ticket que confirmó el proveedor. Se valida antes de
 * gastar el ticket, para que un dato faltante no obligue a repetir el login.
 */
class SocialRegisterRequest extends FormRequest
{
    use ValidatesRegistrant;

    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            ...$this->registrantRules(),
            'signup_token' => ['required', 'string', 'max:128'],
            // RFC 7636: 43 a 128 caracteres sin reservar.
            'code_verifier' => ['required', 'string', 'regex:/\A[A-Za-z0-9\-._~]{43,128}\z/'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return $this->registrantMessages();
    }
}
