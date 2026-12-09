<?php

namespace App\Models\MercadoPublico;

use App\Casts\FechaCalendario;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SolicitudHistorica extends Model
{
    protected $table = 'chilecompra_solicitudes_historicas';

    protected $fillable = [
        'user_id', 'fecha_desde', 'fecha_hasta', 'filtros', 'estado',
        'dias_totales', 'dias_completados', 'notificado',
    ];

    protected $casts = [
        'fecha_desde' => FechaCalendario::class,
        'fecha_hasta' => FechaCalendario::class,
        'filtros' => 'array',
        'notificado' => 'boolean',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
