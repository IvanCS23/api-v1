<?php

namespace App\Services\Registration;

use App\Enums\CompanyPacSetupStatus;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Models\Company;
use App\Models\User;
use App\Services\Registration\Exceptions\EmailAlreadyRegistered;
use Closure;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Registro de clientes: quien se registra crea su propia empresa y queda
 * como su usuario client.
 *
 * En una transacción:
 * - Empresa sin datos fiscales (se capturan en /registro/completar), con
 *   nombre comercial = nombre de la persona, correo de contacto = el suyo
 *   (si ninguna otra empresa lo usa ya: la columna es única) y el alta en
 *   Facturapi en pending.
 * - Usuario client activo, con la fecha en que aceptó los términos.
 * - Paquete de prueba (TrialPackageService).
 * - $within: pasos extra dentro de la misma transacción (el vínculo social).
 *
 * Sin contraseña (registro social) se guarda una al azar que nadie conoce,
 * como al descartar la temporal en FAC-9.
 */
final class SelfRegistrationService
{
    public function __construct(private readonly TrialPackageService $trials) {}

    /**
     * @param  array{first_name: string, last_name: string, email: string, phone: string}  $person
     * @param  (Closure(User): void)|null  $within
     *
     * @throws EmailAlreadyRegistered
     */
    public function register(array $person, #[\SensitiveParameter] ?string $password, bool $emailVerified, ?Closure $within = null): User
    {
        $email = mb_strtolower(trim($person['email']));
        $name = trim(preg_replace('/\s+/u', ' ', trim($person['first_name']).' '.trim($person['last_name'])) ?? '');

        try {
            return DB::transaction(function () use ($person, $password, $emailVerified, $within, $email, $name): User {
                if (User::withTrashed()->where('email', $email)->exists()) {
                    throw new EmailAlreadyRegistered;
                }

                $company = new Company;
                $company->forceFill([
                    'trade_name' => mb_substr($name, 0, 255),
                    'email' => Company::query()->where('email', $email)->exists() ? null : $email,
                    'phone' => $person['phone'],
                    'pac_setup_status' => CompanyPacSetupStatus::Pending,
                    'pac_setup_updated_at' => now(),
                ])->save();

                $user = new User;
                $user->forceFill([
                    'company_id' => $company->id,
                    'name' => $name,
                    'email' => $email,
                    'phone' => $person['phone'],
                    'role' => UserRole::Client,
                    'status' => UserStatus::Active,
                    'password' => $password ?? Str::password(64),
                    'must_change_password' => false,
                    'password_changed_at' => now(),
                    'accepted_terms_at' => now(),
                    'email_verified_at' => $emailVerified ? now() : null,
                ])->save();

                $this->trials->grant($company, $user);

                if ($within !== null) {
                    $within($user);
                }

                return $user;
            });
        } catch (UniqueConstraintViolationException) {
            // Otra petición registró el mismo correo entre la revisión y el INSERT.
            throw new EmailAlreadyRegistered;
        }
    }
}
