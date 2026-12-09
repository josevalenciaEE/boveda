<?php

namespace App\Notifications;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;

class TransferenciaRealizada extends BaseNotification implements ShouldQueue
{
    public function __construct(public string $toName, public int $count, public int $lists = 0) {}

    public static function describe(int $count, int $lists): string
    {
        $parts = [];
        if ($count) {
            $parts[] = "{$count} producto(s)";
        }
        if ($lists) {
            $parts[] = "{$lists} base(s) de datos";
        }

        return implode(' y ', $parts) ?: 'tu bóveda';
    }

    public function toMail(object $notifiable): MailMessage
    {
        $what = self::describe($this->count, $this->lists);

        return $this->securityFooter($this->message()
            ->subject('Transferiste tu bóveda')
            ->greeting('Hola '.$notifiable->name)
            ->line("Transferiste {$what} a {$this->toName}. Ya no eres su dueño o dueña y dejaste de tener acceso."));
    }
}
