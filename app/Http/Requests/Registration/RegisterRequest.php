<?php

namespace App\Http\Requests\Registration;

use App\Concerns\PasswordValidationRules;
use App\Models\User;
use App\Services\Registration\Exceptions\EmailAlreadyRegistered;
use Closure;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Registro de clientes — POST /api/register. Contraseña con las reglas de
 * la 6.32 (PasswordValidationRules). Un correo ya registrado se rechaza con
 * el mensaje acordado (revela que existe; el login ya tiene límite).
 */
class RegisterRequest extends FormRequest
{
    use PasswordValidationRules;
    use ValidatesRegistrant;

    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('email'))) {
            $this->merge(['email' => mb_strtolower(trim($this->input('email')))]);
        }
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            ...$this->registrantRules(),
            'email' => ['required', 'string', 'email', 'max:255', function (string $attribute, mixed $value, Closure $fail): void {
                if (User::withTrashed()->where('email', $value)->exists()) {
                    $fail(EmailAlreadyRegistered::MESSAGE);
                }
            }],
            'password' => $this->passwordRules(),
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            ...$this->registrantMessages(),
            ...$this->passwordMessages(),
            'email.required' => 'Escribe tu correo.',
            'email.email' => 'Escribe un correo válido.',
            'email.max' => 'El correo admite hasta 255 caracteres.',
        ];
    }
}
