<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class DataRecord extends Model
{
    protected $fillable = ['uuid', 'data_list_id', 'ciphertext'];

    protected function casts(): array
    {
        return ['data_list_id' => 'integer'];
    }
}
