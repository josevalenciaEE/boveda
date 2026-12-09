<?php

namespace App\Models\MercadoPublico;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Búsqueda guardada como alerta (simple o avanzada). Equivale a ChilecompraBusqueda de DidaxiaHub. */
class Alerta extends Model
{
    protected $table = 'chilecompra_busquedas';

    protected $fillable = [
        'user_id', 'nombre', 'palabras_clave', 'region_filtro', 'tipo_alerta',
        'filtros_avanzados', 'frecuencia', 'ultima_ejecucion', 'activo',
    ];

    protected $casts = [
        'filtros_avanzados' => 'array',
        'ultima_ejecucion' => 'datetime',
        'activo' => 'boolean',
    ];

    public const FRECUENCIAS = ['diaria' => 'Diaria', 'semanal' => 'Semanal', 'mensual' => 'Mensual'];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function debeEjecutarse(): bool
    {
        if (! $this->activo) {
            return false;
        }
        if (! $this->ultima_ejecucion) {
            return true;
        }
        $dias = match ($this->frecuencia) {
            'diaria' => 1,
            'semanal' => 7,
            'mensual' => 30,
            default => 7,
        };

        // Se comparan días calendario: con Carbon 3 diffInDays devuelve decimales y una alerta diaria
        // revisada a las 08:30:05 quedaba en 0,9999 días a las 08:30:02 del día siguiente (se saltaba un día).
        $tz = config('mercado_publico.zona_horaria');

        return (int) $this->ultima_ejecucion->copy()->timezone($tz)->startOfDay()->diffInDays(now($tz)->startOfDay()) >= $dias;
    }
}
