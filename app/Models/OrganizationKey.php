<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class OrganizationKey extends Model
{
    protected $fillable = ['public_key', 'created_by'];

    public static function current(): ?self
    {
        return static::latest('id')->first();
    }

    public function holders(): HasMany
    {
        return $this->hasMany(OrganizationKeyHolder::class);
    }
}
