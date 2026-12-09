<?php

namespace App\Notifications;

use App\Models\User;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;

/** Aviso al administrador: un usuario sin clave de recuperación pide recuperación asistida (opción B). */
class SolicitudAyudaRecuperacion extends BaseNotification implements ShouldQueue
{
    public function __construct(public int $userId, public string $userName) {}

    public function toMail(object $notifiable): MailMessage
    {
        return $this->message()
            ->subject('Solicitud de recuperación asistida: '.$this->userName)
            ->greeting('Hola '.$notifiable->name)
            ->line($this->userName.' perdió su clave de recuperación y solicita restaurar su acceso.')
            ->line('Antes de proceder, confirma su identidad por un canal distinto al correo (en persona o por teléfono).')
            ->line('La recuperación se realiza desde el panel de administración (usuario #'.$this->userId.').');
    }
}
