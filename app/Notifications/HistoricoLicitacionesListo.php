<?php

namespace App\Notifications;

use App\Models\MercadoPublico\SolicitudHistorica;
use Illuminate\Notifications\Messages\MailMessage;

/** La búsqueda histórica pedida en lenguaje natural ya tiene todos sus días en la base. */
class HistoricoLicitacionesListo extends BaseNotification
{
    public function __construct(public SolicitudHistorica $solicitud) {}

    public function toMail(object $notifiable): MailMessage
    {
        $desde = $this->solicitud->fecha_desde;
        $hasta = $this->solicitud->fecha_hasta;

        return $this->message()
            ->subject('Tu búsqueda histórica de licitaciones ya está lista')
            ->greeting('Hola '.$notifiable->name)
            ->line('Terminamos de reunir la información de Mercado Público para el rango que pediste:')
            ->line('**'.$desde->format('d/m/Y').' – '.$hasta->format('d/m/Y').'**')
            ->line('Ya puedes ver los resultados completos en la plataforma.')
            ->action('Ver resultados', route('mercado.avanzada', array_merge($this->solicitud->filtros ?? [], [
                'fecha_publicacion_desde' => $desde->format('Y-m-d'),
                'fecha_publicacion_hasta' => $hasta->format('Y-m-d'),
            ])));
    }
}
