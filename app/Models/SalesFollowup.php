<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Un correo de seguimiento al cliente: programado en la cola del día, enviado, omitido, cancelado o con error. */
class SalesFollowup extends Model
{
    public const ESTADOS = [
        'pendiente' => 'Por enviar',
        'enviado' => 'Enviado',
        'omitido' => 'Omitido',
        'cancelado' => 'Cancelado',
        'error' => 'No se pudo enviar',
    ];

    protected $fillable = ['uuid', 'sales_lead_id', 'sales_quote_id', 'tipo', 'programado_para', 'estado', 'asunto', 'cuerpo', 'editado_por', 'enviado_at', 'motivo'];

    protected $hidden = ['asunto', 'cuerpo'];

    protected function casts(): array
    {
        return [
            'programado_para' => 'datetime',
            'enviado_at' => 'datetime',
            'asunto' => 'encrypted',
            'cuerpo' => 'encrypted',
        ];
    }

    public function lead(): BelongsTo
    {
        return $this->belongsTo(SalesLead::class, 'sales_lead_id');
    }

    public function quote(): BelongsTo
    {
        return $this->belongsTo(SalesQuote::class, 'sales_quote_id');
    }

    public function payload(): array
    {
        return [
            'uuid' => $this->uuid,
            'prospecto' => $this->lead?->uuid,
            'vendedor_id' => $this->lead?->list?->owner_id,
            'cotizacion' => $this->quote?->uuid,
            'folio' => $this->quote?->folio,
            'tipo' => $this->tipo,
            'estado' => $this->estado,
            'programado_para' => $this->programado_para?->toIso8601String(),
            'enviado_at' => $this->enviado_at?->toIso8601String(),
            'motivo' => $this->motivo,
            'editado' => $this->asunto !== null || $this->cuerpo !== null,
        ];
    }
}
