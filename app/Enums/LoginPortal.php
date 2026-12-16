<?php

namespace App\Enums;

/**
 * Pantallas de inicio de sesión: la app (/login) y la consola administrativa
 * (/admin/login). Es el único lugar que dice qué roles entran por cada una.
 */
enum LoginPortal: string
{
    case App = 'app';
    case Admin = 'admin';

    /**
     * Lo que ve quien no puede entrar, sea por la contraseña o por el portal:
     * nunca se le dice que la cuenta existe en el otro.
     */
    public const INVALID_CREDENTIALS_MESSAGE = 'Las credenciales proporcionadas son incorrectas.';

    /**
     * @return list<UserRole>
     */
    public function roles(): array
    {
        return match ($this) {
            self::Admin => [UserRole::Admin],
            self::App => [UserRole::Client, UserRole::Accountant, UserRole::Sales, UserRole::Employee],
        };
    }

    public function allows(UserRole $role): bool
    {
        return in_array($role, $this->roles(), true);
    }
}
