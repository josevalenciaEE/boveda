<?php

namespace App\Notifications;

use App\Models\MercadoPublico\Alerta;
use App\Models\MercadoPublico\Licitacion;
use Illuminate\Notifications\Messages\MailMessage;

/** Una licitación que llegó por una alerta cierra en menos de 2 días. */
class RecordatorioCierreLicitacion extends BaseNotification
{
    public function __construct(public Licitacion $licitacion, public Alerta $alerta) {}

    public function toMail(object $notifiable): MailMessage
    {
        $nombre = $this->licitacion->nombre ?: $this->licitacion->codigo_externo;

        return $this->message()
            ->subject("Cierra pronto: «{$nombre}»")
            ->greeting('Hola '.$notifiable->name)
            ->line("Te avisamos por tu alerta «{$this->alerta->nombre}»: el plazo para postular está por vencer.")
            ->line('**'.AlertaLicitaciones::md($nombre).'**  '."\n"
                .AlertaLicitaciones::md(($this->licitacion->organismo_nombre ?: '—').' · '.($this->licitacion->region ?: '—')))
            ->line('**Cierra: '.$this->licitacion->fechaLocal('fecha_cierre', 'd/m/Y H:i').'** (hora de Chile)')
            ->line('Si todavía no has revisado el detalle o preparado tu postulación, este es el momento.')
            ->action('Ver detalle', route('mercado.ver', $this->licitacion->id));
    }
}
