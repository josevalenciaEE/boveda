<?php

namespace App\Notifications;

use Illuminate\Notifications\Messages\MailMessage;

class RecuperacionSolicitada extends BaseNotification
{
    public function __construct(public string $url, public int $minutes) {}

    public function toMail(object $notifiable): MailMessage
    {
        return $this->securityFooter($this->message()
            ->subject('Recuperación de acceso a tu bóveda')
            ->greeting('Hola '.$notifiable->name)
            ->line('Recibimos una solicitud para recuperar el acceso a tu cuenta.')
            ->line('Necesitarás tu clave de recuperación y un código de Google Authenticator. Si no tienes la clave, desde el mismo enlace puedes pedir recuperación asistida al administrador.')
            ->action('Recuperar acceso', $this->url)
            ->line('El enlace vence en '.$this->minutes.' minutos y solo funciona una vez.'));
    }
}
