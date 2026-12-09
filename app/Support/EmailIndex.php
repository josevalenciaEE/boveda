<?php

namespace App\Support;

/**
 * Índice ciego del correo: permite buscar usuarios por correo sin guardarlo en claro.
 * Usa una llave derivada de APP_KEY; si se rota APP_KEY hay que recalcular los índices.
 */
final class EmailIndex
{
    public static function normalize(string $email): string
    {
        return mb_strtolower(trim($email));
    }

    public static function hash(string $email): string
    {
        return hash_hmac('sha256', self::normalize($email), self::key());
    }

    /** Sal falsa y estable para correos inexistentes: evita revelar qué cuentas existen. */
    public static function decoySalt(string $email): string
    {
        $raw = hash_hmac('sha256', 'decoy-salt|'.self::normalize($email), self::key(), true);

        return base64_encode(substr($raw, 0, 16));
    }

    private static function key(): string
    {
        return hash_hmac('sha256', 'boveda-email-index', (string) config('app.key'), true);
    }
}
