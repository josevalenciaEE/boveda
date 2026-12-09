<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Plantilla de un seguimiento automático: texto base del equipo (user_id nulo, lo edita un supervisor y decide si el
 * tipo está activo) o versión propia de un vendedor. Sin fila, rige el texto de config/ventas.php.
 */
class SalesTemplate extends Model
{
    protected $fillable = ['tipo', 'user_id', 'asunto', 'cuerpo', 'activo', 'editado_por'];

    protected function casts(): array
    {
        return ['activo' => 'boolean', 'user_id' => 'integer'];
    }

    public static function tipos(): array
    {
        return config('ventas.seguimientos.tipos', []);
    }

    public static function base(string $tipo): ?self
    {
        return static::where('tipo', $tipo)->whereNull('user_id')->first();
    }

    public static function activo(string $tipo): bool
    {
        return (bool) static::base($tipo)?->activo;
    }

    /** Texto que usa una persona: el suyo, el base del equipo o el de fábrica. */
    public static function resolve(string $tipo, ?int $userId): array
    {
        $def = static::tipos()[$tipo] ?? ['asunto' => '', 'cuerpo' => ''];
        $own = $userId && empty($def['solo_base']) ? static::where('tipo', $tipo)->where('user_id', $userId)->first() : null;
        $row = $own ?? static::base($tipo);

        return ['asunto' => $row->asunto ?? $def['asunto'], 'cuerpo' => $row->cuerpo ?? $def['cuerpo'], 'propia' => (bool) $own];
    }
}
