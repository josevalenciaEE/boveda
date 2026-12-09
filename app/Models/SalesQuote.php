<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Cotización de un prospecto. Ítems y totales legibles (el servidor los calcula); los datos del cliente
 * (atención, facturación, despacho, observaciones) van cifrados con la llave de la base Leads del prospecto.
 *
 * Estados: borrador → (por_aprobar) → lista → enviada → aceptada | rechazada | vencida
 */
class SalesQuote extends Model
{
    public const ESTADOS = [
        'borrador' => 'Borrador',
        'por_aprobar' => 'Por aprobar',
        'lista' => 'Lista para enviar',
        'enviada' => 'Enviada',
        'aceptada' => 'Aceptada',
        'rechazada' => 'Rechazada',
        'vencida' => 'Vencida',
    ];

    /** Estados en los que el contenido ya no cambia (el PDF es el definitivo). */
    public const EMITIDAS = ['lista', 'enviada', 'aceptada', 'rechazada', 'vencida'];

    protected $fillable = [
        'uuid', 'folio', 'sales_lead_id', 'estado', 'moneda', 'items', 'descuento_general', 'impuesto_nombre', 'impuesto_pct',
        'bruto', 'neto', 'impuesto', 'total', 'descuento_pct', 'valida_hasta', 'ciphertext', 'creado_por', 'aprobado_por',
        'comentario', 'emitida_at', 'enviada_at', 'cerrada_at', 'revision',
    ];

    protected function casts(): array
    {
        return [
            'items' => 'array',
            'descuento_general' => 'float',
            'impuesto_pct' => 'float',
            'bruto' => 'float',
            'neto' => 'float',
            'impuesto' => 'float',
            'total' => 'float',
            'descuento_pct' => 'float',
            'valida_hasta' => 'date',
            'emitida_at' => 'datetime',
            'enviada_at' => 'datetime',
            'cerrada_at' => 'datetime',
            'revision' => 'integer',
        ];
    }

    public function lead(): BelongsTo
    {
        return $this->belongsTo(SalesLead::class, 'sales_lead_id');
    }

    public function creador(): BelongsTo
    {
        return $this->belongsTo(User::class, 'creado_por');
    }

    public function aprobador(): BelongsTo
    {
        return $this->belongsTo(User::class, 'aprobado_por');
    }

    public static function nuevoFolio(): string
    {
        $prefijo = config('ventas.cotizacion.prefijo', 'COT');
        $anio = now(config('boveda.zona_horaria'))->format('Y');
        $ultimo = static::where('folio', 'like', "{$prefijo}-{$anio}-%")->orderByDesc('folio')->value('folio');
        $n = $ultimo ? ((int) substr($ultimo, strrpos($ultimo, '-') + 1)) + 1 : 1;

        return sprintf('%s-%s-%04d', $prefijo, $anio, $n);
    }

    /** Redondeo según la moneda: sin decimales en pesos chilenos. */
    public static function round(float $n, string $moneda): float
    {
        return round($n, $moneda === 'CLP' ? 0 : 2);
    }

    /**
     * Calcula los totales en el servidor (no se confía en los del navegador).
     *
     * @return array{bruto: float, neto: float, impuesto: float, total: float, descuento_pct: float, items: array}
     */
    public static function totals(array $items, float $descGeneral, float $impuestoPct, string $moneda): array
    {
        $bruto = 0.0;
        $subtotal = 0.0;
        $clean = [];
        foreach ($items as $it) {
            $cant = (float) $it['cantidad'];
            $precio = (float) $it['precio'];
            $lista = isset($it['precio_lista']) && $it['precio_lista'] !== null ? max((float) $it['precio_lista'], $precio) : $precio;
            $desc = min(100, max(0, (float) ($it['descuento'] ?? 0)));
            $linea = self::round($cant * $precio * (1 - $desc / 100), $moneda);
            $bruto += $cant * $lista;
            $subtotal += $linea;
            $clean[] = [
                'producto_id' => $it['producto_id'] ?? null,
                'codigo' => (string) ($it['codigo'] ?? ''),
                'descripcion' => (string) $it['descripcion'],
                'unidad' => (string) ($it['unidad'] ?? ''),
                'cantidad' => $cant,
                'precio' => $precio,
                'precio_lista' => $lista,
                'descuento' => $desc,
                'total' => $linea,
                'ficha_url' => $it['ficha_url'] ?? null,
            ];
        }
        $neto = self::round($subtotal * (1 - $descGeneral / 100), $moneda);
        $impuesto = self::round($neto * $impuestoPct / 100, $moneda);
        $bruto = self::round($bruto, $moneda);

        return [
            'items' => $clean,
            'bruto' => $bruto,
            'neto' => $neto,
            'impuesto' => $impuesto,
            'total' => self::round($neto + $impuesto, $moneda),
            'descuento_pct' => $bruto > 0 ? round(max(0, (1 - $neto / $bruto) * 100), 2) : 0.0,
        ];
    }

    public function requiereAprobacion(): bool
    {
        return $this->descuento_pct > (float) config('ventas.cotizacion.aprobacion_sobre_pct');
    }

    public function payload(): array
    {
        return [
            'uuid' => $this->uuid,
            'folio' => $this->folio,
            'prospecto' => $this->lead?->uuid,
            'base' => $this->lead?->list?->uuid,
            'vendedor_id' => $this->lead?->list?->owner_id,
            'estado' => $this->estado,
            'moneda' => $this->moneda,
            'items' => $this->items,
            'descuento_general' => $this->descuento_general,
            'impuesto_nombre' => $this->impuesto_nombre,
            'impuesto_pct' => $this->impuesto_pct,
            'bruto' => $this->bruto,
            'neto' => $this->neto,
            'impuesto' => $this->impuesto,
            'total' => $this->total,
            'descuento_pct' => $this->descuento_pct,
            'requiere_aprobacion' => $this->requiereAprobacion(),
            'valida_hasta' => $this->valida_hasta?->format('Y-m-d'),
            'ciphertext' => $this->ciphertext,
            'creado_por' => $this->creado_por,
            'creador' => $this->creador?->name,
            'aprobador' => $this->aprobador?->name,
            'comentario' => $this->comentario,
            'emitida_at' => $this->emitida_at?->toIso8601String(),
            'enviada_at' => $this->enviada_at?->toIso8601String(),
            'cerrada_at' => $this->cerrada_at?->toIso8601String(),
            'created_at' => $this->created_at?->toIso8601String(),
            'revision' => $this->revision,
        ];
    }
}
