<?php

namespace App\Notifications;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;

class CalendarioCompartido extends BaseNotification implements ShouldQueue
{
    public function __construct(public string $ownerName, public string $permission) {}

    public function toMail(object $notifiable): MailMessage
    {
        $what = $this->permission === 'edit' ? 'ver, agregar y editar sus tareas' : 'ver sus tareas';

        return $this->message()
            ->subject("{$this->ownerName} compartió su agenda contigo")
            ->greeting('Hola '.$notifiable->name)
            ->line("{$this->ownerName} compartió su agenda contigo. Puedes {$what}.")
            ->action('Abrir el calendario', url('/calendario'));
    }
}
