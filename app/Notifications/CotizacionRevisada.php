<?php

namespace App\Notifications;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;

/** Al vendedor: su cotización fue aprobada o devuelta por un supervisor. */
class CotizacionRevisada extends BaseNotification implements ShouldQueue
{
    public function __construct(public string $folio, public bool $aprobada, public string $supervisor, public ?string $comentario, public string $uuid) {}

    public function toMail(object $notifiable): MailMessage
    {
        $m = $this->message()->greeting('Hola '.$notifiable->name);
        if ($this->aprobada) {
            $m->subject("Ventas: cotización {$this->folio} aprobada")
                ->line("{$this->supervisor} aprobó la cotización {$this->folio}. Ya puedes descargar el PDF y enviarla al cliente.");
        } else {
            $m->subject("Ventas: cotización {$this->folio} devuelta")
                ->line("{$this->supervisor} devolvió la cotización {$this->folio} para corregirla.")
                ->line('Comentario: '.$this->comentario);
        }

        return $m->action('Abrir la cotización', url('/ventas#c-'.$this->uuid));
    }
}
