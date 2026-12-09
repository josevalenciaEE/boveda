<?php

namespace App\Support;

/**
 * Solo con MAIL_MAILER=log (pruebas locales): deja los enlaces de un solo uso en
 * storage/logs/enlaces-locales.log en una línea limpia. En laravel.log el correo queda
 * codificado (quoted-printable) y el enlace se corta, por eso no sirve copiarlo de ahí.
 */
final class DevLinks
{
    public static function record(string $label, string $url, string $email): void
    {
        if (config('mail.default') !== 'log') {
            return;
        }
        $line = sprintf("[%s] %s para %s:\n%s\n\n", now()->timezone(config('boveda.zona_horaria'))->format('d-m-Y H:i:s'), $label, $email, $url);
        file_put_contents(storage_path('logs/enlaces-locales.log'), $line, FILE_APPEND | LOCK_EX);
    }
}
