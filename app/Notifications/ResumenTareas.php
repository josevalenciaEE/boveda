<?php

namespace App\Notifications;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;

/** Resumen diario opcional. Solo horas y cantidades: el contenido de las tareas va cifrado. */
class ResumenTareas extends BaseNotification implements ShouldQueue
{
    /** @param string[] $todayTimes */
    public function __construct(public array $todayTimes, public int $overdue) {}

    public function toMail(object $notifiable): MailMessage
    {
        $n = count($this->todayTimes);
        $m = $this->message()
            ->subject($n ? "Tienes {$n} tarea(s) para hoy" : "Tienes {$this->overdue} tarea(s) atrasada(s)")
            ->greeting('Hola '.$notifiable->name);
        if ($n) {
            $m->line("Para hoy: {$n} tarea(s) — ".implode(', ', $this->todayTimes).'.');
        }
        if ($this->overdue) {
            $m->line("Atrasadas: {$this->overdue} tarea(s) sin finalizar con fecha vencida.");
        }

        return $m->action('Abrir el calendario', url('/calendario'))
            ->line('Puedes desactivar este resumen en el calendario, en "Preferencias".');
    }
}
