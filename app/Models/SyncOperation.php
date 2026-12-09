<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Resultado de un cambio recibido desde un dispositivo (para que los reintentos no lo apliquen dos veces). */
class SyncOperation extends Model
{
    public $timestamps = false;

    protected $fillable = ['trusted_device_id', 'op_id', 'result', 'created_at'];

    protected function casts(): array
    {
        return ['result' => 'array', 'created_at' => 'datetime'];
    }
}
