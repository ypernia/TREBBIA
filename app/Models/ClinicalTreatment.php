<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ClinicalTreatment extends Model
{
    public const STATUSES = ['active' => 'Activo', 'suspended' => 'Suspendido', 'finished' => 'Finalizado', 'cancelled' => 'Cancelado'];

    protected $fillable = ['professional_id', 'name', 'specialty', 'started_on', 'planned_sessions', 'status', 'closed_on', 'closure_reason'];

    public function records()
    {
        return $this->hasMany(ClinicalRecord::class);
    }

    public function professional()
    {
        return $this->belongsTo(Professional::class)->withTrashed();
    }
}
