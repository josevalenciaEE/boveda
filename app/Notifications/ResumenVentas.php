<?php

namespace App\Notifications;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;

/**
 * Resumen diario de Ventas (07:30 de Chile, junto con el del calendario). Sin nombres ni instituciones:
 * esos datos van cifrados; cada línea lleva el enlace a la ficha, que se ve al desbloquear.
 *
 * $hoy / $vencidos: [['resumen' => …, 'enlace' => …, 'fecha' => 'dd-mm'], …]
 * $equipo (solo supervisores): ['vencidos' => [nombre => n], 'hoy' => [nombre => n], 'nuevos' => n, 'ganados' => n, 'perdidos' => n]
 */
class ResumenVentas extends BaseNotification implements ShouldQueue
{
    public const MAX = 15;

    public function __construct(public array $hoy, public array $vencidos, public ?array $equipo = null, public ?array $correos = null) {}

    public function toMail(object $notifiable): MailMessage
    {
        $h = count($this->hoy);
        $v = count($this->vencidos);
        $subject = match (true) {
            $h > 0 && $v > 0 => "Ventas: {$h} seguimiento(s) para hoy y {$v} vencido(s)",
            $h > 0 => "Ventas: {$h} seguimiento(s) para hoy",
            $v > 0 => "Ventas: {$v} seguimiento(s) vencido(s)",
            $this->correos !== null && ! $this->equipo => "Ventas: {$this->correos['cantidad']} correo(s) de seguimiento salen hoy",
            default => 'Ventas: resumen del equipo',
        };
        $m = $this->message()->subject($subject)->greeting('Hola '.$notifiable->name);

        if ($h) {
            $m->line("**Para hoy ({$h}):**");
            $this->lines($m, $this->hoy, false);
        }
        if ($v) {
            $m->line("**Vencidos ({$v}):**");
            $this->lines($m, $this->vencidos, true);
        }
        if ($this->correos) {
            $m->line("**Correos a clientes:** hoy a las {$this->correos['hora']} salen {$this->correos['cantidad']} seguimiento(s) automático(s). Puedes revisarlos, editarlos o cancelarlos antes en Ventas → Seguimientos.");
        }
        if ($this->equipo) {
            $e = $this->equipo;
            if (! empty($e['por_aprobar'])) {
                $m->line("**Cotizaciones por aprobar:** {$e['por_aprobar']}. Revísalas en Ventas → Cotizaciones.");
            }
            if (! empty($e['bandeja'])) {
                $m->line("**Bandeja de entrada:** {$e['bandeja']} prospecto(s) de los sitios web esperan asignación.");
            }
            $m->line('**Equipo:**');
            foreach ($e['vencidos'] as $name => $n) {
                $m->line("- {$name}: {$n} seguimiento(s) vencido(s)".(($e['hoy'][$name] ?? 0) ? ', '.$e['hoy'][$name].' para hoy' : ''));
            }
            foreach (array_diff_key($e['hoy'], $e['vencidos']) as $name => $n) {
                $m->line("- {$name}: {$n} seguimiento(s) para hoy");
            }
            $ayer = array_filter(['nuevos' => $e['nuevos'], 'ganados' => $e['ganados'], 'perdidos' => $e['perdidos']]);
            if ($ayer) {
                $m->line('Ayer: '.implode(', ', array_map(fn ($k, $n) => "{$n} ".match ($k) { 'nuevos' => 'prospecto(s) nuevo(s)', 'ganados' => 'ganado(s)', default => 'perdido(s)' }, array_keys($ayer), $ayer)).'.');
            }
        }

        return $m->action('Abrir Ventas', url('/ventas'))
            ->line('Por seguridad, los nombres no van en el correo: se ven en la ficha al desbloquear la bóveda.')
            ->line('Puedes desactivar este resumen en Ventas → "Avisos por correo".');
    }

    private function lines(MailMessage $m, array $items, bool $withDate): void
    {
        foreach (array_slice($items, 0, self::MAX) as $i) {
            $m->line("- [{$i['resumen']}]({$i['enlace']})".($withDate ? " — desde el {$i['fecha']}" : ''));
        }
        if (count($items) > self::MAX) {
            $m->line('… y '.(count($items) - self::MAX).' más.');
        }
    }
}
