<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ItemAccess extends Model
{
    protected $table = 'item_access';

    protected $fillable = ['vault_item_id', 'user_id', 'sealed_key', 'permission', 'granted_by'];

    protected function casts(): array
    {
        return ['vault_item_id' => 'integer', 'user_id' => 'integer'];
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(VaultItem::class, 'vault_item_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
