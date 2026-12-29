<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class BookingPaymentHold extends Model
{
    protected $fillable = ['business_id', 'booking_payment_order_id', 'professional_id', 'resource_id', 'occupied_from', 'occupied_until', 'expires_at', 'status', 'booking'];

    protected function casts(): array
    {
        return ['expires_at' => 'immutable_datetime', 'booking' => 'array'];
    }

    public function business()
    {
        return $this->belongsTo(Business::class);
    }

    public function order()
    {
        return $this->belongsTo(BookingPaymentOrder::class, 'booking_payment_order_id');
    }
}
