<?php

namespace App\Notifications;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;

/**
 * Aviso inmediato cuando otra persona toca un prospecto (nunca por los cambios propios).
 * Sin nombres: el resumen es "Caliente · Cotizado · $2.500.000 · Chile" y el enlace abre la ficha.
 *
 * $tipo: creado (un supervisor te asignó uno nuevo) | etapa (cambió la etapa de uno tuyo) | cerrado (aviso al supervisor)
 */
class AvisoProspecto extends BaseNotification implements ShouldQueue
{
    public function __construct(
        public string $tipo,
        public string $actor,
        public string $resumen,
        public string $enlace,
        public ?string $etapa = null,
        public ?string $vendedor = null,
    ) {}

    public function toMail(object $notifiable): MailMessage
    {
        $m = $this->message()->greeting('Hola '.$notifiable->name);
        $m = match ($this->tipo) {
            'creado' => $m->subject('Ventas: tienes un prospecto nuevo')
                ->line("{$this->actor} agregó un prospecto a tu base Leads."),
            'baja' => $m->subject('Ventas: un prospecto pidió no recibir más correos')
                ->line('Una persona usó el enlace para darse de baja de los correos. Quedó marcada como "No contactar" y se cancelaron sus seguimientos automáticos.'),
            'etapa' => $m->subject("Ventas: un prospecto tuyo pasó a {$this->etapa}")
                ->line("{$this->actor} cambió la etapa de uno de tus prospectos a **{$this->etapa}**."),
            default => $m->subject("Ventas: prospecto {$this->etapa}".($this->vendedor ? " ({$this->vendedor})" : ''))
                ->line("{$this->actor} marcó un prospecto como **{$this->etapa}**".($this->vendedor && $this->vendedor !== $this->actor ? " en la base de {$this->vendedor}" : '').'.'),
        };

        return $m->line($this->resumen)
            ->action('Abrir la ficha', $this->enlace)
            ->line('Por seguridad, el nombre no va en el correo: se ve en la ficha al desbloquear la bóveda.')
            ->line('Puedes desactivar estos avisos en Ventas → "Avisos por correo".');
    }
}
