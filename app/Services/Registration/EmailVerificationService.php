<?php

namespace App\Services\Registration;

use App\Models\User;
use App\Notifications\VerifyEmailNotification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Registro de clientes — Verificación del correo.
 *
 * - El token (64 caracteres al azar) sólo viaja en el correo; en la base se
 *   guarda su SHA-256.
 * - Un solo enlace vigente por usuario: pedir otro borra los anteriores.
 * - Sirve una vez y vence en TTL_HOURS horas.
 */
final class EmailVerificationService
{
    public const TTL_HOURS = 24;

    /** Crea un enlace nuevo y lo manda (en cola). */
    public function send(User $user): void
    {
        $user->notify(new VerifyEmailNotification($this->issue($user)));
    }

    /**
     * Devuelve el usuario verificado, o null si el token no existe, ya se
     * usó o venció. Idempotente para un correo ya verificado.
     */
    public function verify(#[\SensitiveParameter] string $token): ?User
    {
        return DB::transaction(function () use ($token): ?User {
            $row = DB::table('email_verification_tokens')
                ->where('token_hash', hash('sha256', $token))
                ->lockForUpdate()
                ->first();

            if ($row === null) {
                return null;
            }

            // Un solo uso: se borra aunque haya vencido.
            DB::table('email_verification_tokens')->where('id', $row->id)->delete();

            if (now()->greaterThan($row->expires_at)) {
                return null;
            }

            $user = User::query()->lockForUpdate()->find($row->user_id);

            if ($user === null) {
                return null;
            }

            if ($user->email_verified_at === null) {
                $user->forceFill(['email_verified_at' => now()])->save();
            }

            DB::table('email_verification_tokens')->where('user_id', $user->id)->delete();

            return $user;
        });
    }

    private function issue(User $user): string
    {
        $token = Str::random(64);

        DB::transaction(function () use ($user, $token): void {
            DB::table('email_verification_tokens')->where('user_id', $user->id)->delete();
            DB::table('email_verification_tokens')->insert([
                'user_id' => $user->id,
                'token_hash' => hash('sha256', $token),
                'expires_at' => now()->addHours(self::TTL_HOURS),
                'created_at' => now(),
            ]);
        });

        return $token;
    }
}
