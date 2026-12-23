<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class WorkBreak extends Model
{
    protected $fillable = ['business_id', 'professional_id', 'weekday', 'starts_at', 'ends_at', 'label', 'is_active'];

    protected $casts = ['weekday' => 'integer', 'is_active' => 'boolean'];

    public function professional()
    {
        return $this->belongsTo(Professional::class)->withTrashed();
    }
}
