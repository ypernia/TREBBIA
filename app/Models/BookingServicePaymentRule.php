<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class BookingServicePaymentRule extends Model
{
    protected $fillable = ['business_id', 'service_id', 'mode', 'deposit'];

    public function business()
    {
        return $this->belongsTo(Business::class);
    }

    public function service()
    {
        return $this->belongsTo(Service::class);
    }
}
