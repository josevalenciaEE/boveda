<?php

namespace App\Notifications;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;

/** Aviso a los administradores: alguien pide invitar a una persona externa a su agenda. */
class InvitacionCalendarioSolicitada extends BaseNotification implements ShouldQueue
{
    public function __construct(public string $requesterName, public string $inviteeName, public string $inviteeEmail) {}

    public function toMail(object $notifiable): MailMessage
    {
        return $this->message()
            ->subject("Solicitud de invitación: {$this->inviteeName}")
            ->greeting('Hola '.$notifiable->name)
            ->line("{$this->requesterName} quiere compartir su agenda con {$this->inviteeName} ({$this->inviteeEmail}), que aún no tiene cuenta en la plataforma.")
            ->line('Si la apruebas, se creará su cuenta y recibirá el correo de activación. Al activarla podrá ver la agenda.')
            ->action('Revisar la solicitud', url('/admin/usuarios#solicitudes'));
    }
}
