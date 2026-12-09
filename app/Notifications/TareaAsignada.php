<?php

namespace App\Notifications;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;

class TareaAsignada extends BaseNotification implements ShouldQueue
{
    public function __construct(public string $actorName, public string $agendaOwner, public string $when, public string $taskUuid, public bool $subtask = false, public ?string $offlineAt = null) {}

    public function toMail(object $notifiable): MailMessage
    {
        $what = $this->subtask ? 'subtarea' : 'tarea';
        $m = $this->message()
            ->subject("{$this->actorName} te asignó una {$what} para el {$this->when}")
            ->greeting('Hola '.$notifiable->name)
            ->line("{$this->actorName} te asignó como responsable de una {$what} del {$this->when} (agenda de {$this->agendaOwner}).");
        if ($this->offlineAt) {
            $m->line("La asignación se registró sin conexión el {$this->offlineAt}.");
        }

        return $m
            ->line('La verás en tu calendario aunque no tengas acceso a esa agenda. El detalle no se incluye en el correo porque va cifrado.')
            ->action('Ver la tarea', url('/calendario#tarea/'.$this->taskUuid));
    }
}
