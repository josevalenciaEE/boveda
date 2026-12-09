<?php

namespace App\Notifications;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;

class InvitacionCalendarioResuelta extends BaseNotification implements ShouldQueue
{
    public function __construct(public string $inviteeName, public bool $approved) {}

    public function toMail(object $notifiable): MailMessage
    {
        $m = $this->message()->greeting('Hola '.$notifiable->name);
        if (! $this->approved) {
            return $m->subject("No se aprobó la invitación de {$this->inviteeName}")
                ->line("Un administrador no aprobó invitar a {$this->inviteeName} a la plataforma, por lo que no podrá ver tu agenda.")
                ->line('Si crees que es un error, conversa con el administrador.');
        }

        return $m->subject("Se aprobó la invitación de {$this->inviteeName}")
            ->line("{$this->inviteeName} recibió el correo para activar su cuenta.")
            ->line('Cuando la active, abre tu calendario: el acceso a tu agenda se completará automáticamente (la llave se cifra en tu navegador).')
            ->action('Abrir el calendario', url('/calendario'));
    }
}
