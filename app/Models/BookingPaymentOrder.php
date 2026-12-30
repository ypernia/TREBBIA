<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class BookingPaymentOrder extends Model
{
    public function mercadoPagoTestAccount()
    {
        return $this->belongsTo(MercadoPagoTestAccount::class);
    }

    public function statusLabel(): string
    {
        return match ($this->status) {
            'in_person' => 'Por cobrar presencialmente',
            'pending' => $this->expires_at?->isPast() ? 'Vencido' : 'Pendiente',
            'processing' => 'En procesamiento',
            'rejected' => 'Rechazado',
            'paid' => $this->balanceMinor() > 0 ? 'Anticipo recibido' : 'Pagado',
            'expired' => 'Vencido',
            'review' => 'Requiere revisión',
            default => $this->status,
        };
    }

    public function appliedMinor(): int
    {
        return (int) $this->movements->whereIn('kind', ['online', 'in_person'])->sum('amount_minor')
            - (int) $this->movements->where('kind', 'refund')->sum('amount_minor');
    }

    public function balanceMinor(): ?int
    {
        if (! $this->appointment || $this->appointment->status === Appointment::STATUS_CANCELLED) {
            return null;
        }

        return max(0, $this->total_minor - $this->appliedMinor());
    }

    protected $fillable = ['business_id', 'booking_request_id', 'appointment_id', 'reference', 'request_key', 'provider', 'status', 'currency', 'total_minor', 'due_minor', 'policy', 'expires_at'];

    protected function casts(): array
    {
        return ['policy' => 'array', 'expires_at' => 'immutable_datetime'];
    }

    public function business()
    {
        return $this->belongsTo(Business::class);
    }

    public function appointment()
    {
        return $this->belongsTo(Appointment::class);
    }

    public function bookingRequest()
    {
        return $this->belongsTo(BookingRequest::class);
    }

    public function movements()
    {
        return $this->hasMany(BookingPaymentMovement::class);
    }

    public function hold()
    {
        return $this->hasOne(BookingPaymentHold::class);
    }
}
