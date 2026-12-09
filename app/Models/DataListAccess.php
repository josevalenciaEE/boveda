<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DataListAccess extends Model
{
    protected $table = 'data_list_access';

    protected $fillable = ['data_list_id', 'user_id', 'sealed_key', 'permission', 'granted_by'];

    protected function casts(): array
    {
        return ['data_list_id' => 'integer', 'user_id' => 'integer'];
    }

    public function list(): BelongsTo
    {
        return $this->belongsTo(DataList::class, 'data_list_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
