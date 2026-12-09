<?php

namespace App\Casts;

use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Día calendario sin hora ni zona (p. ej. "2026-11-04" en Chile).
 * El cast 'date' de Laravel guarda "Y-m-d 00:00:00", que en SQLite no coincide con where('fecha', 'Y-m-d');
 * este cast guarda siempre "Y-m-d" y devuelve Carbon al inicio de ese día.
 */
class FechaCalendario implements CastsAttributes
{
    public function get(Model $model, string $key, mixed $value, array $attributes): ?Carbon
    {
        return $value === null ? null : Carbon::parse(substr((string) $value, 0, 10))->startOfDay();
    }

    public function set(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        return $value instanceof \DateTimeInterface ? $value->format('Y-m-d') : substr((string) $value, 0, 10);
    }
}
