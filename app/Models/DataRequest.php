<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Solicitud de derechos del titular (Ley 21.719). El dato de la persona se guarda cifrado con APP_KEY. */
class DataRequest extends Model
{
    public const TIPOS = [
        'acceso' => 'Acceso',
        'rectificacion' => 'Rectificación',
        'supresion' => 'Supresión',
        'oposicion' => 'Oposición',
        'portabilidad' => 'Portabilidad',
        'bloqueo' => 'Bloqueo temporal',
    ];

    public const CANALES = ['correo' => 'Correo', 'formulario' => 'Formulario web', 'presencial' => 'Presencial', 'telefono' => 'Teléfono', 'otro' => 'Otro'];

    /** Tipos tras los cuales la persona no debe volver a cargarse en las bases (lista de exclusión). */
    public const EXCLUYEN = ['supresion', 'oposicion'];

    protected $fillable = [
        'folio', 'tipo', 'titular', 'canal', 'recibida_el', 'vence_el', 'prorrogada', 'motivo_prorroga',
        'notas', 'estado', 'respuesta', 'creada_por', 'cerrada_por', 'cerrada_el',
    ];

    protected function casts(): array
    {
        return [
            'titular' => 'encrypted:array',
            'recibida_el' => 'date',
            'vence_el' => 'date',
            'prorrogada' => 'boolean',
            'cerrada_el' => 'datetime',
        ];
    }

    public function reviews(): HasMany
    {
        return $this->hasMany(DataRequestReview::class);
    }

    public function creador(): BelongsTo
    {
        return $this->belongsTo(User::class, 'creada_por');
    }

    public function cerrador(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cerrada_por');
    }

    public function tipoLabel(): string
    {
        return self::TIPOS[$this->tipo] ?? $this->tipo;
    }

    /** Siguiente folio del año: SOL-2026-0001. */
    public static function nuevoFolio(): string
    {
        $anio = now(config('boveda.zona_horaria'))->format('Y');
        $ultimo = static::where('folio', 'like', "SOL-{$anio}-%")->orderByDesc('folio')->value('folio');
        $n = $ultimo ? ((int) substr($ultimo, -4)) + 1 : 1;

        return sprintf('SOL-%s-%04d', $anio, $n);
    }
}
