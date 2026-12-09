<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Revisión de una persona del equipo: qué encontró e hizo en SUS bases (solo conteos; el anexo va cifrado). */
class DataRequestReview extends Model
{
    public const ESTADOS = [
        'pendiente' => 'Pendiente',
        'sin_coincidencias' => 'Sin coincidencias',
        'procesado' => 'Procesado',
        'sin_bases' => 'Sin bases de datos',
    ];

    protected $fillable = ['data_request_id', 'user_id', 'estado', 'resumen', 'anexo', 'anexo_llaves', 'notas', 'revisado_el'];

    protected $hidden = ['anexo', 'anexo_llaves'];

    protected function casts(): array
    {
        return ['resumen' => 'array', 'anexo_llaves' => 'array', 'revisado_el' => 'datetime'];
    }

    public function request(): BelongsTo
    {
        return $this->belongsTo(DataRequest::class, 'data_request_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
