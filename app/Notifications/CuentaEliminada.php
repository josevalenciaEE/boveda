<?php

namespace App\Notifications;

use Illuminate\Notifications\Messages\MailMessage;

/** Sin cola: se envía antes de borrar la cuenta (el usuario ya no existirá al procesarse una cola). */
class CuentaEliminada extends BaseNotification
{
    public function __construct(public string $name, public bool $porAdmin = true) {}

    public function toMail(object $notifiable): MailMessage
    {
        return $this->message()
            ->subject('Tu cuenta de la bóveda fue eliminada')
            ->greeting('Hola '.$this->name)
            ->line($this->porAdmin
                ? 'Un administrador de '.config('empresa.nombre').' eliminó tu cuenta de la bóveda de contraseñas.'
                : 'Confirmamos que eliminaste tu cuenta de la bóveda de contraseñas de '.config('empresa.nombre').'.')
            ->line('Se borraron de forma definitiva tus datos de cuenta y los productos que habías guardado. Los registros de seguridad se conservan por el plazo indicado en la política de tratamiento de datos.')
            ->line('Si tienes dudas sobre el tratamiento de tus datos, escribe a '.(config('empresa.email_datos') ?: config('mail.from.address')).'.');
    }
}
