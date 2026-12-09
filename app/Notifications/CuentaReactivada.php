<?php

namespace App\Notifications;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;

class CuentaReactivada extends BaseNotification implements ShouldQueue
{
    public function toMail(object $notifiable): MailMessage
    {
        return $this->message()
            ->subject('Tu acceso a la bóveda fue reactivado')
            ->greeting('Hola '.$notifiable->name)
            ->line('Ya puedes volver a ingresar a la bóveda de '.config('empresa.nombre').' con tu contraseña maestra y Google Authenticator.')
            ->action('Ingresar', url('/login'));
    }
}
