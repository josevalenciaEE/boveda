<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Entrada del buzón de prospectos: llega cifrada desde el formulario público y espera que un supervisor la asigne. */
class SalesInbox extends Model
{
    protected $table = 'sales_inbox';

    protected $fillable = ['uuid', 'sitio', 'ciphertext', 'llaves', 'pais', 'contacto_canal', 'contacto_dato', 'consentimiento_at', 'consentimiento_version', 'acuse_at'];

    protected $hidden = ['contacto_dato'];

    protected function casts(): array
    {
        return [
            'llaves' => 'array',
            'contacto_dato' => 'encrypted',
            'consentimiento_at' => 'datetime',
            'acuse_at' => 'datetime',
        ];
    }

    /** Lo que recibe el navegador de un supervisor (o del custodio de la organización): solo su llave sellada. */
    public function payloadFor(?int $userId, bool $org = false): array
    {
        return [
            'uuid' => $this->uuid,
            'sitio' => $this->sitio,
            'sitio_nombre' => config("buzon.sitios.{$this->sitio}.nombre", $this->sitio),
            'ciphertext' => $this->ciphertext,
            'llave' => $org ? ($this->llaves['org'] ?? null) : ($this->llaves[(string) $userId] ?? null),
            'pais' => $this->pais,
            'contacto_canal' => $this->contacto_canal,
            'consentimiento_at' => $this->consentimiento_at?->toIso8601String(),
            'acuse_at' => $this->acuse_at?->toIso8601String(),
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
