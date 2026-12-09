<?php

namespace App\Notifications;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;

/**
 * Aviso de reasignación de prospectos (módulo Ventas). No incluye datos de los prospectos:
 * solo cuántos, quién lo hizo y si se usó la llave de la organización.
 *
 * $rol: recibe | entrega | supervisor
 */
class ProspectosReasignados extends BaseNotification implements ShouldQueue
{
    public function __construct(public int $cantidad, public string $rol, public string $actor, public bool $porOrganizacion) {}

    public function toMail(object $notifiable): MailMessage
    {
        $n = $this->cantidad === 1 ? '1 prospecto' : "{$this->cantidad} prospectos";
        $como = $this->porOrganizacion ? ' usando la llave de la organización' : '';
        $mail = $this->message()->greeting('Hola '.$notifiable->name);

        $mail = match ($this->rol) {
            'recibe' => $mail->subject("Te asignaron {$n}")->line("{$this->actor} te asignó {$n}{$como}. Ya aparecen en tu tablero de Ventas."),
            'entrega' => $mail->subject("Se reasignaron {$n} tuyos")->line("{$this->actor} pasó {$n} de tu base Leads a otra persona{$como}."),
            default => $mail->subject("Reasignación de {$n}")->line("{$this->actor} reasignó {$n}{$como}."),
        };
        if ($this->porOrganizacion) {
            $mail->line('Esta operación queda registrada en Auditoría. Si no la esperabas, avisa a un administrador.');
        }

        return $mail->action('Abrir Ventas', url('/ventas'));
    }
}
