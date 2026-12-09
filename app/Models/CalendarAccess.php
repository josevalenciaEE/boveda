<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CalendarAccess extends Model
{
    protected $table = 'calendar_access';

    protected $fillable = ['calendar_id', 'user_id', 'sealed_key', 'permission', 'granted_by'];

    protected function casts(): array
    {
        return ['calendar_id' => 'integer', 'user_id' => 'integer'];
    }

    public function calendar(): BelongsTo
    {
        return $this->belongsTo(Calendar::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
