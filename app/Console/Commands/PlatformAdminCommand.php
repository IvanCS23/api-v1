<?php

namespace App\Console\Commands;

use App\Enums\AuditAction;
use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Único camino para dar o quitar el permiso de operador de la plataforma
 * (edición de la biblioteca y los tips). No existe endpoint para esto, a propósito.
 *
 * Cada cambio queda en audit_logs (platform_admin_granted / platform_admin_revoked)
 * con source = console y sin actor (lo ejecuta el operador del servidor).
 */
class PlatformAdminCommand extends Command
{
    protected $signature = 'platform:admin {email : Correo del usuario} {--revoke : Quitar el permiso}';

    protected $description = 'Da o quita el permiso de operador de la plataforma (biblioteca y tips).';

    public function handle(): int
    {
        $email = mb_strtolower(trim((string) $this->argument('email')));
        $user = User::query()->whereRaw('LOWER(email) = ?', [$email])->first();

        if ($user === null) {
            $this->error('No existe un usuario con ese correo.');

            return self::FAILURE;
        }

        $grant = ! $this->option('revoke');

        if ((bool) $user->is_platform_admin === $grant) {
            $this->line($grant ? 'El usuario ya tiene el permiso. Sin cambios.' : 'El usuario no tiene el permiso. Sin cambios.');

            return self::SUCCESS;
        }

        $verb = $grant ? 'DAR' : 'QUITAR';

        if (! $this->confirm("¿{$verb} el permiso de operador de la plataforma a {$user->email} (usuario {$user->id}, empresa {$user->company_id})?")) {
            $this->line('Sin cambios.');

            return self::SUCCESS;
        }

        DB::transaction(function () use ($user, $grant): void {
            $user->forceFill(['is_platform_admin' => $grant])->save();

            AuditLog::create([
                'company_id' => $user->company_id,
                'user_id' => $user->id,
                'actor_id' => null,
                'action' => ($grant ? AuditAction::PlatformAdminGranted : AuditAction::PlatformAdminRevoked)->value,
                'ip_address' => null,
                'user_agent' => null,
                'metadata' => ['source' => 'console'],
                'created_at' => now(),
            ]);
        });

        $this->info($grant ? 'Permiso otorgado.' : 'Permiso retirado.');

        return self::SUCCESS;
    }
}
