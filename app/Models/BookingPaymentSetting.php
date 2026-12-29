<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class BookingPaymentSetting extends Model
{
    protected $fillable = ['business_id', 'grant_mode', 'monthly_fee_minor', 'grant_expires_at', 'enabled', 'provider', 'mode', 'deposit', 'payment_minutes'];

    protected function casts(): array
    {
        return ['enabled' => 'boolean', 'grant_expires_at' => 'immutable_datetime'];
    }

    public function business()
    {
        return $this->belongsTo(Business::class);
    }
}
