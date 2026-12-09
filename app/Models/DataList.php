<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Base de datos interna. El servidor solo ve sobres cifrados y la cantidad de registros. */
class DataList extends Model
{
    public const MAX_RECORDS = 20000;

    protected $fillable = ['uuid', 'owner_id', 'meta_ciphertext', 'owner_key', 'revision', 'record_count'];

    protected function casts(): array
    {
        return ['owner_id' => 'integer', 'revision' => 'integer', 'record_count' => 'integer'];
    }

    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_id');
    }

    public function accesses(): HasMany
    {
        return $this->hasMany(DataListAccess::class);
    }

    public function records(): HasMany
    {
        return $this->hasMany(DataRecord::class);
    }
}
