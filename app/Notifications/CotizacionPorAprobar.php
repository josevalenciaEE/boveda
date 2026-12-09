<?php

namespace App\Notifications;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;

/** A supervisores: una cotización supera el descuento permitido y espera aprobación. Sin datos del cliente. */
class CotizacionPorAprobar extends BaseNotification implements ShouldQueue
{
    public function __construct(public string $folio, public string $vendedor, public string $total, public float $descuento, public string $uuid) {}

    public function toMail(object $notifiable): MailMessage
    {
        $pct = rtrim(rtrim(number_format($this->descuento, 2, ',', '.'), '0'), ',');

        return $this->message()
            ->subject("Ventas: cotización {$this->folio} por aprobar ({$pct} % de descuento)")
            ->greeting('Hola '.$notifiable->name)
            ->line("{$this->vendedor} emitió la cotización {$this->folio} por {$this->total}, con un descuento total de {$pct} % sobre el precio de lista.")
            ->line('Supera el descuento permitido sin aprobación: revísala y apruébala o devuélvela con un comentario.')
            ->action('Revisar la cotización', url('/ventas#c-'.$this->uuid));
    }
}
