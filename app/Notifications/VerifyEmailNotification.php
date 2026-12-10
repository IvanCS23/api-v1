<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Registro de clientes — Enlace para verificar el correo, hacia Next.js.
 *
 * Igual que el de la 6.32: el token va después de `#` (no llega a ningún
 * servidor ni queda en el Referer), en cola, de un solo uso. Vence en
 * EmailVerificationService::TTL_HOURS horas.
 */
class VerifyEmailNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(#[\SensitiveParameter] public readonly string $token) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject('Verifica tu correo')
            ->greeting('¡Bienvenido a FacturaPro!')
            ->line('Confirma que este correo es tuyo para activar la creación de tu organización de facturación.')
            ->action('Verificar correo', self::url($this->token))
            ->line('El enlace vence en 24 horas y sólo funciona una vez.')
            ->line('Si no creaste una cuenta, ignora este correo.')
            ->salutation('FacturaPro');
    }

    public static function url(#[\SensitiveParameter] string $token): string
    {
        return rtrim((string) config('app.frontend_url'), '/')
            .'/verificar-correo#'
            .http_build_query(['token' => $token], '', '&', PHP_QUERY_RFC3986);
    }
}
