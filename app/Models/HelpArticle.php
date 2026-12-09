<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Pregunta y respuesta del asistente de ayuda. No contiene datos personales. */
class HelpArticle extends Model
{
    protected $fillable = ['clave', 'categoria', 'titulo', 'variantes', 'respuesta', 'perfiles', 'modulo', 'activo', 'orden', 'editado_at', 'editado_por'];

    protected function casts(): array
    {
        return ['perfiles' => 'array', 'activo' => 'boolean', 'orden' => 'integer', 'consultas' => 'integer', 'util' => 'integer', 'no_util' => 'integer', 'editado_at' => 'datetime'];
    }

    /** Lo que recibe el asistente (sin estadísticas). */
    public function payload(): array
    {
        return [
            'id' => $this->id,
            'categoria' => $this->categoria,
            'titulo' => $this->titulo,
            'variantes' => array_values(array_filter(array_map('trim', preg_split('/\R/', (string) $this->variantes)))),
            'respuesta' => $this->respuesta,
            'orden' => $this->orden,
            'consultas' => $this->consultas,
        ];
    }

    /** Lo que ve el administrador en ChatBot. */
    public function adminPayload(): array
    {
        return $this->payload() + [
            'clave' => $this->clave,
            'perfiles' => $this->perfiles ?? [],
            'modulo' => $this->modulo,
            'activo' => $this->activo,
            'util' => $this->util,
            'no_util' => $this->no_util,
            'editado_at' => $this->editado_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
