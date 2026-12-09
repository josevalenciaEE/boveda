<?php

namespace App\Support;

/** Tokens de un solo uso (invitación, recuperación): se envía el valor en claro, se guarda solo su hash. */
final class Tokens
{
    /** @return array{0:string,1:string} [token en claro, hash] */
    public static function make(): array
    {
        $plain = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');

        return [$plain, self::hash($plain)];
    }

    public static function hash(string $plain): string
    {
        return hash('sha256', $plain);
    }
}
