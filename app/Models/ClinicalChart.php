<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ClinicalChart extends Model
{
    protected $fillable = ['client_id', 'business_id', 'number'];

    public function identifier(): string
    {
        return sprintf('HC-%06d', $this->number);
    }

    public function client()
    {
        return $this->belongsTo(Client::class)->withTrashed();
    }

    public function professionals()
    {
        return $this->belongsToMany(Professional::class, 'clinical_chart_professional');
    }

    public function records()
    {
        return $this->hasMany(ClinicalRecord::class);
    }

    public function latestRecord()
    {
        return $this->hasOne(ClinicalRecord::class)->ofMany(['record_date' => 'max', 'id' => 'max'],
            fn ($query) => $query->where('status', ClinicalRecord::STATUS_FINAL)->whereNull('original_record_id'));
    }

    public function treatments()
    {
        return $this->hasMany(ClinicalTreatment::class);
    }
}
