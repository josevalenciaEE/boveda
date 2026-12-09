<?php

namespace App\Models\MercadoPublico;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class LicitacionItem extends Model
{
    protected $table = 'chilecompra_licitacion_items';

    // proveedor_rut_normalizado faltaba en el original: el filtro y el historial por RUT no encontraban nada
    protected $fillable = [
        'licitacion_id', 'correlativo', 'codigo_producto', 'codigo_categoria', 'categoria',
        'nombre_producto', 'descripcion', 'unidad_medida', 'cantidad',
        'proveedor_rut', 'proveedor_rut_normalizado', 'proveedor_nombre', 'cantidad_adjudicada', 'monto_unitario',
    ];

    protected $casts = [
        'cantidad' => 'float',
        'cantidad_adjudicada' => 'float',
        'monto_unitario' => 'float',
    ];

    public function licitacion(): BelongsTo
    {
        return $this->belongsTo(Licitacion::class, 'licitacion_id');
    }
}
