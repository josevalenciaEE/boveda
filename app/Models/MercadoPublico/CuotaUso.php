<?php

namespace App\Models\MercadoPublico;

use App\Casts\FechaCalendario;
use Illuminate\Database\Eloquent\Model;

/** Llamadas a la API por día (hora de Chile). */
class CuotaUso extends Model
{
    protected $table = 'chilecompra_cuota_uso';

    protected $fillable = ['fecha', 'consultas_usadas'];

    protected $casts = [
        'fecha' => FechaCalendario::class,
    ];
}
