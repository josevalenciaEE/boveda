<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Base de los correos. Regla: ningún correo incluye datos de la bóveda ni secretos.
 * Los que llevan un enlace con token se envían sin cola (no implementan ShouldQueue)
 * para que el token no quede guardado en la tabla jobs.
 */
abstract class BaseNotification extends Notification
{
    use Queueable;

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    protected function message(): MailMessage
    {
        return (new MailMessage)
            ->greeting('Hola')
            ->salutation('— '.config('empresa.nombre'));
    }

    protected function securityFooter(MailMessage $m): MailMessage
    {
        return $m->line('Si no reconoces esta actividad, responde a este correo o escribe a '.(config('empresa.email_datos') ?: config('mail.from.address')).'.');
    }
}
