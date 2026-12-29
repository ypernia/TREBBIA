<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class BookingPaymentMovement extends Model
{
    protected $fillable = ['business_id', 'booking_payment_order_id', 'recorded_by', 'external_reference', 'kind', 'amount_minor', 'currency'];

    public function business()
    {
        return $this->belongsTo(Business::class);
    }

    public function order()
    {
        return $this->belongsTo(BookingPaymentOrder::class, 'booking_payment_order_id');
    }
}
