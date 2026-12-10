<?php

namespace App\Services\Auth;

use App\Enums\SocialProvider;
use App\Models\User;

/**
 * Resultado de un canje válido del login social: el usuario y el proveedor
 * con el que entró (para la auditoría).
 */
final readonly class SocialLoginGrant
{
    public function __construct(
        public User $user,
        public SocialProvider $provider,
    ) {}
}
