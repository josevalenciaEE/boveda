<?php

namespace App\Support;

use RuntimeException;

/**
 * Cifrado del lado del servidor compatible con el navegador (vault-crypto.js), para los prospectos que llegan por
 * webhook (p. ej. WPForms): se cifran al recibirlos y la versión legible no se guarda.
 *
 *  - Sobre AES-256-GCM: "v1.<iv base64>.<cifrado+tag base64>", con AAD opcional (igual que aesEncrypt).
 *  - Llave sellada con RSA-OAEP SHA-256 / MGF1 SHA-256 (WebCrypto). openssl_public_encrypt solo trae OAEP con SHA-1,
 *    así que el relleno OAEP (RFC 8017 §7.1.1) se arma aquí y se cifra con RSA sin relleno.
 */
class BuzonCrypto
{
    public static function newKey(): string
    {
        return random_bytes(32);
    }

    public static function envelope(string $key, string $plaintext, ?string $aad = null): string
    {
        $iv = random_bytes(12);
        $tag = '';
        $ct = openssl_encrypt($plaintext, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag, (string) $aad, 16);
        if ($ct === false) {
            throw new RuntimeException('No se pudo cifrar el prospecto.');
        }

        return 'v1.'.base64_encode($iv).'.'.base64_encode($ct.$tag);
    }

    /** Sella $message (la llave AES) para una llave pública SPKI en base64, con RSA-OAEP SHA-256. */
    public static function seal(string $spkiB64, string $message): string
    {
        $pem = "-----BEGIN PUBLIC KEY-----\n".chunk_split($spkiB64, 64, "\n")."-----END PUBLIC KEY-----\n";
        $pub = openssl_pkey_get_public($pem);
        if ($pub === false) {
            throw new RuntimeException('Llave pública no válida.');
        }
        $k = intdiv(openssl_pkey_get_details($pub)['bits'] + 7, 8);
        $hLen = 32;
        $mLen = strlen($message);
        if ($mLen > $k - 2 * $hLen - 2) {
            throw new RuntimeException('Mensaje demasiado largo para RSA-OAEP.');
        }
        $lHash = hash('sha256', '', true);
        $db = $lHash.str_repeat("\0", $k - $mLen - 2 * $hLen - 2)."\x01".$message;
        $seed = random_bytes($hLen);
        $maskedDb = $db ^ self::mgf1($seed, $k - $hLen - 1);
        $maskedSeed = $seed ^ self::mgf1($maskedDb, $hLen);
        $em = "\0".$maskedSeed.$maskedDb;
        if (! openssl_public_encrypt($em, $out, $pub, OPENSSL_NO_PADDING)) {
            throw new RuntimeException('No se pudo sellar la llave.');
        }

        return base64_encode($out);
    }

    private static function mgf1(string $seed, int $len): string
    {
        $out = '';
        for ($i = 0; strlen($out) < $len; $i++) {
            $out .= hash('sha256', $seed.pack('N', $i), true);
        }

        return substr($out, 0, $len);
    }
}
