<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Pregunta que el asistente no supo responder (sin el nombre de quien la hizo; se borra a los 90 días). */
class HelpQuestion extends Model
{
    protected $fillable = ['huella', 'texto', 'perfiles', 'pagina', 'veces', 'help_article_id', 'resuelta_at'];

    protected function casts(): array
    {
        return ['veces' => 'integer', 'resuelta_at' => 'datetime'];
    }

    public function payload(): array
    {
        return [
            'id' => $this->id, 'texto' => $this->texto, 'perfiles' => $this->perfiles, 'pagina' => $this->pagina, 'veces' => $this->veces,
            'articulo' => $this->help_article_id, 'resuelta_at' => $this->resuelta_at?->toIso8601String(),
            'created_at' => $this->created_at?->toIso8601String(), 'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
