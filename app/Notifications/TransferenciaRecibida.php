<?php

namespace App\Notifications;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;

class TransferenciaRecibida extends BaseNotification implements ShouldQueue
{
    public function __construct(public string $fromName, public int $count, public int $lists = 0) {}

    public function toMail(object $notifiable): MailMessage
    {
        $what = TransferenciaRealizada::describe($this->count, $this->lists);

        return $this->message()
            ->subject("{$this->fromName} te transfirió su bóveda")
            ->greeting('Hola '.$notifiable->name)
            ->line("{$this->fromName} te transfirió {$what}. Ahora eres su dueño o dueña: puedes verlos, editarlos, compartirlos y eliminarlos.")
            ->line('Aparecerán en tu bóveda y en Bases de datos la próxima vez que las abras.')
            ->action('Abrir la plataforma', url('/inicio'));
    }
}
