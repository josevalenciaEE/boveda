<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Agenda personal (una por usuario). Su nombre y etiquetas van cifrados. */
class Calendar extends Model
{
    protected $fillable = ['uuid', 'owner_id', 'meta_ciphertext', 'owner_key', 'revision'];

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
        return $this->hasMany(CalendarAccess::class);
    }

    public function invitations(): HasMany
    {
        return $this->hasMany(CalendarInvitation::class);
    }

    public function tasks(): HasMany
    {
        return $this->hasMany(Task::class);
    }

    /** owner | edit | view | null */
    public function permissionFor(User $user): ?string
    {
        if ($this->owner_id === (int) $user->id) {
            return 'owner';
        }

        return CalendarAccess::where('calendar_id', $this->id)->where('user_id', $user->id)->value('permission');
    }
}
