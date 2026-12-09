<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Correo que pidió no recibir más mensajes: solo su huella (HMAC con APP_KEY), nunca el correo. */
class SalesSuppression extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['huella', 'origen'];

    public static function huella(string $correo): string
    {
        $key = (string) config('app.key');

        return hash_hmac('sha256', mb_strtolower(trim($correo)), 'baja|'.$key);
    }

    public static function bloqueado(?string $correo): bool
    {
        return $correo !== null && $correo !== '' && static::where('huella', static::huella($correo))->exists();
    }
}
