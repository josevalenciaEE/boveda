<?php

namespace App\Notifications;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;

class IntentosFallidos extends BaseNotification implements ShouldQueue
{
    public function __construct(public ?string $ip, public int $minutes, public string $stage = 'contraseña') {}

    public function toMail(object $notifiable): MailMessage
    {
        return $this->securityFooter($this->message()
            ->subject('Bloqueamos intentos de acceso a tu cuenta')
            ->greeting('Hola '.$notifiable->name)
            ->line('Hubo varios intentos fallidos de '.$this->stage.' para tu cuenta desde la IP '.($this->ip ?? 'desconocida').'.')
            ->line('Bloqueamos nuevos intentos por '.$this->minutes.' minutos. Tus datos siguen cifrados y no fueron expuestos.')
            ->line('Si no fuiste tú, te recomendamos cambiar tu contraseña maestra.'));
    }
}
