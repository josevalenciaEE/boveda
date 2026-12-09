<?php

namespace App\Models;

use App\Support\Tokens;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AccountRecovery extends Model
{
    protected $fillable = ['user_id', 'token_hash', 'expires_at', 'verified_at', 'used_at'];

    protected function casts(): array
    {
        return ['expires_at' => 'datetime', 'verified_at' => 'datetime', 'used_at' => 'datetime'];
    }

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
