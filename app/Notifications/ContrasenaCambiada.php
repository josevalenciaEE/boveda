<?php

namespace App\Notifications;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;

class ContrasenaCambiada extends BaseNotification implements ShouldQueue
{
    public function __construct(public ?string $ip, public string $when, public string $via) {}

    public function toMail(object $notifiable): MailMessage
    {
        return $this->securityFooter($this->message()
            ->subject('Tu contraseña maestra cambió')
            ->greeting('Hola '.$notifiable->name)
            ->line('La contraseña maestra de tu cuenta se cambió ('.$this->via.').')
            ->line('Fecha: '.$this->when.' · IP: '.($this->ip ?? 'desconocida'))
            ->line('Se generó una clave de recuperación nueva; la anterior ya no sirve. Todas las demás sesiones se cerraron.'));
    }
}
