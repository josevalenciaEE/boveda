<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Incident extends Model
{
    public const SEVERITIES = ['baja' => 'Baja', 'media' => 'Media', 'alta' => 'Alta', 'critica' => 'Crítica'];

    public const STATUSES = ['abierto' => 'Abierto', 'en_curso' => 'En curso', 'cerrado' => 'Cerrado'];

    protected $fillable = [
        'title', 'description', 'severity', 'status', 'detected_at', 'data_affected', 'subjects_affected',
        'sensitive_data', 'reasonable_risk', 'agency_notified_at', 'subjects_notified_at', 'measures', 'source',
        'created_by', 'created_by_label',
    ];

    protected function casts(): array
    {
        return [
            'detected_at' => 'datetime',
            'agency_notified_at' => 'datetime',
            'subjects_notified_at' => 'datetime',
            'sensitive_data' => 'boolean',
            'reasonable_risk' => 'boolean',
            'subjects_affected' => 'integer',
        ];
    }

    /** Ley 21.719: riesgo razonable → informar a la Agencia. */
    public function requiresAgencyNotice(): bool
    {
        return $this->reasonable_risk;
    }

    /** Ley 21.719: datos sensibles, de menores de 14 o financieros → informar también a los titulares. */
    public function requiresSubjectsNotice(): bool
    {
        return $this->reasonable_risk && $this->sensitive_data;
    }

    /** Obligaciones de notificación pendientes. */
    public function pendingNotices(): array
    {
        $pending = [];
        if ($this->requiresAgencyNotice() && ! $this->agency_notified_at) {
            $pending[] = 'Agencia';
        }
        if ($this->requiresSubjectsNotice() && ! $this->subjects_notified_at) {
            $pending[] = 'titulares';
        }

        return $pending;
    }
}
