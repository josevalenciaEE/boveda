<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Producto del catálogo de Ventas. Precios por moneda: { "CLP": 150000, "USD": 160 }. No es dato personal. */
class SalesProduct extends Model
{
    protected $fillable = ['codigo', 'nombre', 'descripcion', 'unidad', 'ficha_url', 'precios', 'activo'];

    protected function casts(): array
    {
        return ['precios' => 'array', 'activo' => 'boolean'];
    }

    public function payload(): array
    {
        return [
            'id' => $this->id, 'codigo' => $this->codigo, 'nombre' => $this->nombre, 'descripcion' => $this->descripcion,
            'unidad' => $this->unidad, 'ficha_url' => $this->ficha_url, 'precios' => (object) ($this->precios ?? []), 'activo' => $this->activo,
        ];
    }
}
