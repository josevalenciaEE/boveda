<?php

namespace App\Models\MercadoPublico;

use App\Casts\FechaCalendario;
use Illuminate\Database\Eloquent\Model;

/** Días calendario (hora de Chile) ya sincronizados por completo. */
class CoberturaDiaria extends Model
{
    protected $table = 'chilecompra_cobertura_diaria';

    protected $fillable = ['fecha', 'cantidad_licitaciones', 'sincronizado_at'];

    protected $casts = [
        'fecha' => FechaCalendario::class,
        'sincronizado_at' => 'datetime',
    ];
}
