<?php

namespace App\Notifications;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;

class CuentaActivada extends BaseNotification implements ShouldQueue
{
    public function toMail(object $notifiable): MailMessage
    {
        return $this->securityFooter($this->message()
            ->subject('Tu cuenta quedó activada')
            ->greeting('Hola '.$notifiable->name)
            ->line('Tu cuenta en la bóveda de '.config('empresa.nombre').' quedó activa con verificación en dos pasos.')
            ->line('Recuerda guardar tu clave de recuperación en un lugar seguro y fuera de este computador.')
            ->action('Ir a la plataforma', url('/inicio')));
    }
}
