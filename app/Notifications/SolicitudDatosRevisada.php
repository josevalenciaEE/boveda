<?php

namespace App\Notifications;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;

/** Aviso a administradores: todo el equipo terminó de revisar una solicitud de derechos. */
class SolicitudDatosRevisada extends BaseNotification implements ShouldQueue
{
    public function __construct(public string $folio, public string $tipo) {}

    public function toMail(object $notifiable): MailMessage
    {
        return $this->message()
            ->subject("Solicitud {$this->folio} lista para responder")
            ->greeting('Hola '.$notifiable->name)
            ->line("Todas las personas del equipo terminaron de revisar sus bases de datos para la solicitud de {$this->tipo} {$this->folio}.")
            ->line('Ya puedes descargar el certificado con el anexo para el titular y cerrar la solicitud.')
            ->action('Ver la solicitud', url('/bases-de-datos#solicitudes'));
    }
}
