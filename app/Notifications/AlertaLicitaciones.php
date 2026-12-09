<?php

namespace App\Notifications;

use App\Models\MercadoPublico\Alerta;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Support\Collection;

/**
 * Licitaciones nuevas para una alerta guardada (máx. 3 en el correo + "y N más", cada una enlazada al detalle
 * para incentivar el ingreso). Se envía en el momento (sin cola), como en DidaxiaHub: solo se marcan como
 * notificadas si el envío no falló.
 */
class AlertaLicitaciones extends BaseNotification
{
    public function __construct(public Alerta $alerta, public Collection $resultados) {}

    public function toMail(object $notifiable): MailMessage
    {
        $total = $this->resultados->count();
        $donde = $this->alerta->region_filtro ? ' en '.$this->alerta->region_filtro : '';

        $m = $this->message()
            ->subject("Nuevas licitaciones para «{$this->alerta->nombre}»")
            ->greeting('Hola '.$notifiable->name)
            ->line("Encontramos {$total} licitación(es) nueva(s) que calzan con «{$this->alerta->palabras_clave}»{$donde}:");

        foreach ($this->resultados->take(3) as $lic) {
            $m->line('**['.self::md($lic->nombre ?: $lic->codigo_externo).']('.route('mercado.ver', $lic->id).')**  '."\n"
                .self::md(($lic->organismo_nombre ?: '—').' · '.($lic->region ?: '—').' · Cierra: '.$lic->fechaLocal('fecha_cierre', 'd/m/Y H:i')));
        }
        if ($total > 3) {
            $m->line('Y '.($total - 3).' más…');
        }

        return $m
            ->line('Entra a la plataforma para ver el detalle completo de cada licitación (ítems, montos y el enlace a Mercado Público) antes de que cierre el plazo.')
            ->action('Ver todos los resultados', $this->alerta->filtros_avanzados
                ? route('mercado.avanzada', $this->alerta->filtros_avanzados)
                : route('mercado.buscar', array_filter(['q' => $this->alerta->palabras_clave, 'region' => $this->alerta->region_filtro])))
            ->line('Puedes pausar o eliminar esta alerta en Mercado Público → Mis alertas.');
    }

    /** Texto seguro dentro de Markdown (los nombres de licitaciones traen corchetes, asteriscos, etc.). */
    public static function md(string $s): string
    {
        return preg_replace('/([\\\\`*_\[\]()#+!|<>])/', '\\\\$1', $s);
    }
}
