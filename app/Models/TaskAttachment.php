<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Storage;

/** Adjunto cifrado en el navegador. Se elimina del servidor al vencer (14 días por defecto). */
class TaskAttachment extends Model
{
    protected $fillable = ['uuid', 'task_id', 'uploaded_by', 'meta_ciphertext', 'size', 'path', 'expires_at'];

    protected function casts(): array
    {
        return ['expires_at' => 'datetime', 'size' => 'integer', 'task_id' => 'integer'];
    }

    protected static function booted(): void
    {
        // al borrar la fila (o la tarea en cascada desde Eloquent) se borra también el archivo
        static::deleting(fn (TaskAttachment $a) => Storage::disk('local')->delete($a->path));
    }

    public function task(): BelongsTo
    {
        return $this->belongsTo(Task::class);
    }
}
