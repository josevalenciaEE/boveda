<?php

namespace App\Notifications;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;

class NuevoInicioSesion extends BaseNotification implements ShouldQueue
{
    public function __construct(public ?string $ip, public ?string $agent, public string $when) {}

    public function toMail(object $notifiable): MailMessage
    {
        return $this->securityFooter($this->message()
            ->subject('Nuevo inicio de sesión en tu bóveda')
            ->greeting('Hola '.$notifiable->name)
            ->line('Detectamos un inicio de sesión desde un dispositivo o navegador nuevo:')
            ->line('Fecha: '.$this->when)
            ->line('IP: '.($this->ip ?? 'desconocida'))
            ->line('Navegador: '.($this->agent ?? 'desconocido'))
            ->line('Si fuiste tú, no necesitas hacer nada.'));
    }
}
