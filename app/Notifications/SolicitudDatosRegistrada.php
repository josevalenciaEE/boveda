<?php

namespace App\Notifications;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;

/**
 * Aviso al equipo: hay una solicitud de derechos y cada persona debe revisar sus bases de datos.
 * Por privacidad, el correo NO incluye el dato del titular: solo se ve dentro de la bóveda.
 */
class SolicitudDatosRegistrada extends BaseNotification implements ShouldQueue
{
    public function __construct(public string $folio, public string $tipo, public string $vence) {}

    public function toMail(object $notifiable): MailMessage
    {
        return $this->message()
            ->subject("Solicitud de datos {$this->folio} ({$this->tipo}): revisa tus bases de datos")
            ->greeting('Hola '.$notifiable->name)
            ->line("Se registró una solicitud de **{$this->tipo}** de datos personales (folio {$this->folio}), según la Ley 21.719.")
            ->line('Cada persona debe revisar las bases de datos a las que tiene acceso: como van cifradas, nadie más puede hacerlo por ti.')
            ->line("Plazo para responder al titular: **{$this->vence}**.")
            ->action('Revisar mis bases de datos', url('/bases-de-datos#solicitudes'))
            ->line('Por privacidad, los datos de la persona no se incluyen en este correo: los verás dentro de la bóveda.');
    }
}
