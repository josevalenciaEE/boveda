<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Cambio enviado por la Academia, cifrado al recibirlo, a la espera de que la responsable lo incorpore. */
class AcademiaInbox extends Model
{
    protected $table = 'academia_inbox';

    protected $fillable = ['uuid', 'clave', 'tipo', 'ciphertext', 'llaves'];

    protected function casts(): array
    {
        return ['llaves' => 'array'];
    }
}
