<?php

namespace App\Services\Auth;

use App\Enums\SocialProvider;

/**
 * Registro de clientes: lo que el proveedor confirmó de una persona sin
 * cuenta en FacturaPro (correo verificado). Viaja sólo en caché, dentro del
 * ticket de registro.
 */
final readonly class SocialSignupProfile
{
    public function __construct(
        public SocialProvider $provider,
        public string $providerUserId,
        public string $email,
        public string $name,
    ) {}
}
