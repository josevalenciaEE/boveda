<?php

namespace App\Models;

use App\Support\EmailIndex;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Solicitud para invitar a alguien externo a ver una agenda. La aprueba un administrador. */
class CalendarInvitation extends Model
{
    public const PENDING = 'pendiente';
    public const APPROVED = 'aprobada';
    public const REJECTED = 'rechazada';
    public const COMPLETED = 'completada';

    protected $fillable = ['calendar_id', 'requested_by', 'name', 'email', 'permission', 'status', 'user_id', 'resolved_by', 'resolved_at'];

    protected $hidden = ['email_hash'];

    protected function casts(): array
    {
        return ['email' => 'encrypted', 'resolved_at' => 'datetime', 'calendar_id' => 'integer', 'user_id' => 'integer', 'requested_by' => 'integer'];
    }

    protected static function booted(): void
    {
        static::saving(function (CalendarInvitation $inv) {
            if ($inv->isDirty('email')) {
                $inv->email_hash = EmailIndex::hash($inv->email);
            }
        });
    }

    public function calendar(): BelongsTo
    {
        return $this->belongsTo(Calendar::class);
    }

    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
