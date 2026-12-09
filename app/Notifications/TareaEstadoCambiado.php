<?php

namespace App\Notifications;

use App\Models\Task;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;

/** Aviso de cambio de estado. Sin título ni notas: van cifrados y no salen en correos. */
class TareaEstadoCambiado extends BaseNotification implements ShouldQueue
{
    public function __construct(
        public string $actorName,
        public string $agendaOwner,
        public string $when,
        public string $from,
        public string $to,
        public string $taskUuid,
        public bool $subtask = false,
        public ?string $offlineAt = null,
    ) {}

    public function toMail(object $notifiable): MailMessage
    {
        $to = Task::statusLabel($this->to);
        $what = $this->subtask ? 'subtarea' : 'tarea';
        $m = $this->message()
            ->subject(ucfirst($what)." del {$this->when}: {$to}")
            ->greeting('Hola '.$notifiable->name)
            ->line("{$this->actorName} cambió una {$what} del {$this->when} (agenda de {$this->agendaOwner}) de «".Task::statusLabel($this->from)."» a «{$to}».");
        if ($this->offlineAt) {
            $m->line("El cambio se registró sin conexión el {$this->offlineAt} y se sincronizó después.");
        }

        return $m
            ->line('Por seguridad, el título y las notas no se incluyen en el correo: ábrela en el calendario para ver el detalle.')
            ->action('Ver la tarea', url('/calendario#tarea/'.$this->taskUuid));
    }
}
