<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Tarea. Fechas, estado y responsables en claro; título, notas, prioridad y etiqueta cifrados. */
class Task extends Model
{
    public const STATUSES = [
        'pendiente' => 'Pendiente',
        'en_proceso' => 'En proceso',
        'en_espera' => 'En espera',
        'en_revision' => 'En revisión',
        'finalizada' => 'Finalizada',
        'cancelada' => 'Cancelada',
    ];

    public const CLOSED = ['finalizada', 'cancelada'];

    public const MAX_ASSIGNEES = 20;

    protected $fillable = ['uuid', 'calendar_id', 'parent_id', 'created_by', 'starts_at', 'ends_at', 'all_day', 'status', 'ciphertext', 'calendar_key', 'revision', 'status_changed_by', 'status_changed_at'];

    protected function casts(): array
    {
        return [
            'starts_at' => 'datetime', 'ends_at' => 'datetime', 'all_day' => 'boolean', 'status_changed_at' => 'datetime',
            'calendar_id' => 'integer', 'parent_id' => 'integer', 'created_by' => 'integer', 'revision' => 'integer',
        ];
    }

    public static function statusLabel(string $status): string
    {
        return self::STATUSES[$status] ?? $status;
    }

    public function calendar(): BelongsTo
    {
        return $this->belongsTo(Calendar::class);
    }

    /** Tarea principal (las subtareas tienen un solo nivel). */
    public function parent(): BelongsTo
    {
        return $this->belongsTo(Task::class, 'parent_id');
    }

    public function subtasks(): HasMany
    {
        return $this->hasMany(Task::class, 'parent_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function assignees(): HasMany
    {
        return $this->hasMany(TaskAssignee::class);
    }

    public function attachments(): HasMany
    {
        return $this->hasMany(TaskAttachment::class);
    }

    /** Fecha límite efectiva (fin, o inicio si no tiene fin). */
    public function dueAt(): \Illuminate\Support\Carbon
    {
        return $this->ends_at ?? $this->starts_at;
    }

    public function isOverdue(): bool
    {
        return ! in_array($this->status, self::CLOSED, true) && $this->dueAt()->isPast();
    }
}
