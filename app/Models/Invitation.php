<?php

namespace App\Models;

use App\Support\Tokens;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Invitation extends Model
{
    protected $fillable = ['user_id', 'token_hash', 'created_by', 'expires_at', 'used_at'];

    protected function casts(): array
    {
        return ['expires_at' => 'datetime', 'used_at' => 'datetime'];
    }

    /** Busca una invitación vigente por su token en claro (solo se guarda el hash). */
    public static function findValid(string $plainToken): ?self
    {
        return static::where('token_hash', Tokens::hash($plainToken))
            ->whereNull('used_at')
            ->where('expires_at', '>', now())
            ->first();
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
