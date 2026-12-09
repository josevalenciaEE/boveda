<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Datos operativos de un prospecto (módulo Ventas). La ficha (nombre, institución, notas) está cifrada
 * en data_records con el mismo uuid; el vendedor es el dueño de la base "Leads" (data_lists.owner_id).
 */
class SalesLead extends Model
{
    public const META = [
        'origen', 'etapa', 'puntaje', 'temperatura', 'pais', 'monto_estimado', 'moneda', 'motivo_perdida',
        'ultimo_contacto_at', 'proximo_seguimiento_at', 'tarea_uuid',
    ];

    protected $fillable = [
        'uuid', 'data_list_id', 'origen', 'etapa', 'puntaje', 'temperatura', 'pais', 'monto_estimado', 'moneda',
        'motivo_perdida', 'ultimo_contacto_at', 'proximo_seguimiento_at', 'tarea_uuid', 'contacto_canal',
        'contacto_dato', 'consentimiento_at', 'consentimiento_version', 'cerrado_at', 'creado_por', 'primer_contacto_at',
        'saludo_nombre', 'saludo_institucion', 'seguimiento_pausado',
    ];

    protected $hidden = ['contacto_dato', 'saludo_nombre', 'saludo_institucion'];

    protected function casts(): array
    {
        return [
            'data_list_id' => 'integer',
            'puntaje' => 'integer',
            'monto_estimado' => 'decimal:2',
            'contacto_dato' => 'encrypted',
            'saludo_nombre' => 'encrypted',
            'saludo_institucion' => 'encrypted',
            'seguimiento_pausado' => 'boolean',
            'ultimo_contacto_at' => 'datetime',
            'proximo_seguimiento_at' => 'datetime',
            'consentimiento_at' => 'datetime',
            'cerrado_at' => 'datetime',
            'primer_contacto_at' => 'datetime',
        ];
    }

    public function quotes(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(SalesQuote::class);
    }

    public function followups(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(SalesFollowup::class);
    }

    public function list(): BelongsTo
    {
        return $this->belongsTo(DataList::class, 'data_list_id');
    }

    public static function etapaCerrada(string $etapa): bool
    {
        return (bool) (config("ventas.etapas.$etapa.cerrada") ?? false);
    }

    /**
     * Descripción para correos, sin datos personales (el nombre y la institución van cifrados):
     * "Caliente · Cotizado · $2.500.000 · Chile".
     */
    public function resumen(): string
    {
        $monto = null;
        if ($this->monto_estimado !== null && $this->moneda) {
            $n = (float) $this->monto_estimado;
            $monto = match ($this->moneda) {
                'CLP' => '$'.number_format($n, 0, ',', '.'),
                'USD' => 'US$'.number_format($n, 2, ',', '.'),
                default => $this->moneda.' '.number_format($n, 2, ',', '.'),
            };
        }

        return implode(' · ', array_filter([
            $this->temperatura ? config("ventas.temperaturas.{$this->temperatura}") : 'Prospecto',
            config("ventas.etapas.{$this->etapa}.nombre", $this->etapa),
            $monto,
            $this->pais ? config("ventas.paises.{$this->pais}", $this->pais) : null,
        ]));
    }

    public function enlace(): string
    {
        return url('/ventas#p-'.$this->uuid);
    }

    /** Lo que ve el navegador. El dato de contacto se entrega enmascarado (el completo está en la ficha cifrada). */
    public function payload(): array
    {
        return [
            'uuid' => $this->uuid,
            'base' => $this->list?->uuid,
            'vendedor_id' => $this->list?->owner_id,
            'origen' => $this->origen,
            'etapa' => $this->etapa,
            'puntaje' => $this->puntaje,
            'temperatura' => $this->temperatura,
            'pais' => $this->pais,
            'monto_estimado' => $this->monto_estimado !== null ? (float) $this->monto_estimado : null,
            'moneda' => $this->moneda,
            'motivo_perdida' => $this->motivo_perdida,
            'ultimo_contacto_at' => $this->ultimo_contacto_at?->toIso8601String(),
            'proximo_seguimiento_at' => $this->proximo_seguimiento_at?->toIso8601String(),
            'tarea_uuid' => $this->tarea_uuid,
            'contacto_canal' => $this->contacto_canal,
            'consentimiento_at' => $this->consentimiento_at?->toIso8601String(),
            'cerrado_at' => $this->cerrado_at?->toIso8601String(),
            'primer_contacto_at' => $this->primer_contacto_at?->toIso8601String(),
            'saludo' => $this->saludo_nombre !== null || $this->saludo_institucion !== null,
            'seguimiento_pausado' => (bool) $this->seguimiento_pausado,
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
