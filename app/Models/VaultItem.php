<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Registro de la bóveda. El servidor solo ve el sobre cifrado. */
class VaultItem extends Model
{
    protected $fillable = ['uuid', 'owner_id', 'ciphertext', 'owner_key', 'revision'];

    protected function casts(): array
    {
        return ['owner_id' => 'integer', 'revision' => 'integer'];
    }

    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_id');
    }

    public function accesses(): HasMany
    {
        return $this->hasMany(ItemAccess::class);
    }
}
