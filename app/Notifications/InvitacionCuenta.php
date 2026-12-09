<?php

namespace App\Notifications;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Support\Carbon;

class InvitacionCuenta extends BaseNotification
{
    public function __construct(public string $url, public Carbon $expiresAt) {}

    public function toMail(object $notifiable): MailMessage
    {
        return $this->message()
            ->subject('Tu acceso a la bóveda de '.config('empresa.nombre'))
            ->greeting('Hola '.$notifiable->name)
            ->line('Se creó una cuenta para ti en la bóveda de contraseñas de '.config('empresa.nombre').'.')
            ->line('Al activarla definirás tu contraseña maestra y configurarás Google Authenticator. Nadie más conocerá tu contraseña maestra, ni siquiera el administrador.')
            ->action('Activar mi cuenta', $this->url)
            ->line('El enlace vence el '.$this->expiresAt->timezone(config('boveda.zona_horaria'))->format('d-m-Y H:i').' y solo funciona una vez.');
    }
}
