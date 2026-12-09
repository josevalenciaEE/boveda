<?php

namespace App\Support;

/**
 * Reglas de validación para el material cifrado que llega desde el navegador.
 * El servidor no puede descifrarlo, pero sí verificar forma y tamaño.
 */
final class CryptoRules
{
    public const B64 = '[A-Za-z0-9+\/]+={0,2}';

    /** Sobre AES-GCM "v1.<iv>.<ciphertext>" */
    public static function envelope(int $max = 20000): array
    {
        return ['required', 'string', 'max:'.$max, 'regex:/^v1\.'.self::B64.'\.'.self::B64.'$/'];
    }

    public static function base64(int $max = 4096): array
    {
        return ['required', 'string', 'max:'.$max, 'regex:/^'.self::B64.'$/'];
    }

    /** authKey: 32 bytes en base64 = 44 caracteres */
    public static function authKey(): array
    {
        return ['required', 'string', 'size:44', 'regex:/^'.self::B64.'$/'];
    }

    /** sal de 16 bytes en base64 = 24 caracteres */
    public static function salt(): array
    {
        return ['required', 'string', 'size:24', 'regex:/^'.self::B64.'$/'];
    }

    public static function iterations(): array
    {
        return ['required', 'integer', 'min:'.config('boveda.kdf_iterations'), 'max:10000000'];
    }

    /** Llave RSA-3072 SPKI en base64 (~560 caracteres) o RSA-OAEP sellado (512 caracteres). */
    public static function rsa(): array
    {
        return self::base64(1200);
    }
}
