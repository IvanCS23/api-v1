<?php

namespace App\Services\Auth;

/**
 * Registro de clientes: resultado del canje de un código de registro. El
 * frontend guarda el token (signup_token) en sessionStorage, nunca en la URL,
 * y lo manda con el code_verifier a POST /api/register/social.
 */
final readonly class SocialSignupTicket
{
    public function __construct(
        public string $token,
        public string $email,
        public string $name,
    ) {}
}
