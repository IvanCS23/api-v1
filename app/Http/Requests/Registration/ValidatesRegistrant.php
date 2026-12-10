<?php

namespace App\Http\Requests\Registration;

/**
 * Registro de clientes: datos de la persona que comparten el registro con
 * correo y el registro con Google/Microsoft.
 */
trait ValidatesRegistrant
{
    /** @return array<string, mixed> */
    protected function registrantRules(): array
    {
        return [
            'first_name' => ['required', 'string', 'max:100'],
            'last_name' => ['required', 'string', 'max:100'],
            // Dígitos con lada opcional (+52), espacios o guiones.
            'phone' => ['required', 'string', 'max:20', 'regex:/^\+?[0-9][0-9 \-]{6,18}[0-9]$/'],
            'accepted_terms' => ['accepted'],
        ];
    }

    /** @return array<string, string> */
    protected function registrantMessages(): array
    {
        return [
            'first_name.required' => 'Escribe tu nombre.',
            'first_name.max' => 'El nombre admite hasta 100 caracteres.',
            'last_name.required' => 'Escribe tus apellidos.',
            'last_name.max' => 'Los apellidos admiten hasta 100 caracteres.',
            'phone.required' => 'Escribe tu teléfono.',
            'phone.max' => 'El teléfono admite hasta 20 caracteres.',
            'phone.regex' => 'Escribe un teléfono válido (sólo números, con lada opcional).',
            'accepted_terms.accepted' => 'Debes aceptar los términos y condiciones.',
        ];
    }
}
