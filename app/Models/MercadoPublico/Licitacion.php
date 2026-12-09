<?php

namespace App\Models\MercadoPublico;

use App\Casts\FechaCalendario;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Licitación pública (dato abierto de Mercado Público). Las fechas se guardan en UTC. */
class Licitacion extends Model
{
    protected $table = 'chilecompra_licitaciones';

    // tipo_comprador faltaba en el original: Laravel lo descartaba al guardar y el filtro quedaba vacío
    protected $fillable = [
        'codigo_externo', 'nombre', 'descripcion', 'codigo_estado', 'estado', 'tipo',
        'organismo_codigo', 'organismo_nombre', 'tipo_comprador', 'region', 'comuna', 'moneda', 'monto_estimado',
        'fecha_publicacion', 'fecha_cierre', 'fecha_adjudicacion', 'fecha_sincronizada',
    ];

    protected $casts = [
        'fecha_publicacion' => 'datetime',
        'fecha_cierre' => 'datetime',
        'fecha_adjudicacion' => 'datetime',
        'fecha_sincronizada' => FechaCalendario::class,
        'monto_estimado' => 'float',
    ];

    /** Estados de la API (CodigoEstado). */
    public const ESTADOS = [5 => 'Publicada', 6 => 'Cerrada', 7 => 'Desierta', 8 => 'Adjudicada', 18 => 'Revocada', 19 => 'Suspendida'];

    public function items(): HasMany
    {
        return $this->hasMany(LicitacionItem::class, 'licitacion_id');
    }

    public function urlFicha(): string
    {
        return 'https://www.mercadopublico.cl/Procurement/Modules/RFB/DetailsAcquisition.aspx?qs='.urlencode($this->codigo_externo);
    }

    /** Fecha en hora de Chile para mostrar ('—' si no hay). */
    public function fechaLocal(string $campo, string $formato = 'd/m/Y'): string
    {
        $valor = $this->{$campo};

        return $valor ? $valor->copy()->timezone(config('mercado_publico.zona_horaria'))->format($formato) : '—';
    }
}
