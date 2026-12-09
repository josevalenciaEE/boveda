<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class OrganizationKeyHolder extends Model
{
    protected $fillable = ['organization_key_id', 'user_id', 'protected_private_key'];

    protected $hidden = ['protected_private_key'];

    public function organizationKey(): BelongsTo
    {
        return $this->belongsTo(OrganizationKey::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
