<?php

namespace App\Models\MercadoPublico;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class NotificacionEnviada extends Model
{
    protected $table = 'chilecompra_notificaciones_enviadas';

    public $timestamps = false;

    protected $fillable = ['busqueda_id', 'licitacion_id', 'enviado_at', 'recordatorio_enviado'];

    protected $casts = [
        'enviado_at' => 'datetime',
        'recordatorio_enviado' => 'boolean',
    ];

    public function busqueda(): BelongsTo
    {
        return $this->belongsTo(Alerta::class, 'busqueda_id');
    }

    public function licitacion(): BelongsTo
    {
        return $this->belongsTo(Licitacion::class, 'licitacion_id');
    }
}
