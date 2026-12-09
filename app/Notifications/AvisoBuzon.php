<?php

namespace App\Notifications;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;

/** Aviso a supervisores: llegó un prospecto al buzón desde un sitio web. Sin datos de la persona (van cifrados). */
class AvisoBuzon extends BaseNotification implements ShouldQueue
{
    public function __construct(public string $sitio, public ?string $pais = null) {}

    public function toMail(object $notifiable): MailMessage
    {
        return $this->message()
            ->subject("Ventas: nuevo prospecto desde {$this->sitio}")
            ->greeting('Hola '.$notifiable->name)
            ->line("Llegó un prospecto a la bandeja de entrada desde {$this->sitio}".($this->pais ? " ({$this->pais})" : '').'. Está esperando que lo asignes.')
            ->action('Abrir la bandeja', url('/ventas#bandeja'))
            ->line('Por seguridad, sus datos no van en el correo: se ven al desbloquear la bóveda.')
            ->line('Puedes desactivar estos avisos en Ventas → "Avisos por correo".');
    }
}
