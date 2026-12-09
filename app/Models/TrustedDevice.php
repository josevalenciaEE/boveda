<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Teléfono o computador vinculado para usar el calendario sin conexión. */
class TrustedDevice extends Model
{
    public const DAYS = 30;

    protected $fillable = ['uuid', 'user_id', 'name', 'token_hash', 'user_agent', 'last_sync_at', 'expires_at'];

    protected $hidden = ['token_hash'];

    protected function casts(): array
    {
        return ['last_sync_at' => 'datetime', 'expires_at' => 'datetime', 'user_id' => 'integer'];
    }

    public static function hashToken(string $token): string
    {
        return hash('sha256', $token);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function isValid(): bool
    {
        return $this->expires_at->isFuture();
    }
}
