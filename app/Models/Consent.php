<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Consent extends Model
{
    public const POLITICA = 'politica_tratamiento';
    public const INFO_RECUPERACION = 'informacion_recuperacion';

    protected $fillable = ['user_id', 'type', 'version', 'ip_address', 'accepted_at', 'withdrawn_at'];

    protected function casts(): array
    {
        return ['accepted_at' => 'datetime', 'withdrawn_at' => 'datetime'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
