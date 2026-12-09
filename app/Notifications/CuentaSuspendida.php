<?php

namespace App\Notifications;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;

class CuentaSuspendida extends BaseNotification implements ShouldQueue
{
    public function toMail(object $notifiable): MailMessage
    {
        return $this->message()
            ->subject('Tu acceso a la bóveda fue suspendido')
            ->greeting('Hola '.$notifiable->name)
            ->line('Un administrador de '.config('empresa.nombre').' suspendió tu acceso a la bóveda de contraseñas.')
            ->line('Tus datos siguen guardados y cifrados. Si crees que es un error, contacta al administrador.');
    }
}
