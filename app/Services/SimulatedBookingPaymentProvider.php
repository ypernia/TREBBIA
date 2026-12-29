<?php

namespace App\Services;

use App\Contracts\BookingPaymentProvider;
use App\Models\BookingPaymentOrder;
use Illuminate\Support\Facades\URL;

class SimulatedBookingPaymentProvider implements BookingPaymentProvider
{
    public function checkoutUrl(BookingPaymentOrder $order): string
    {
        abort_unless(app(BookingPaymentPolicy::class)->simulatorAvailable() && $order->provider === 'simulated', 404);

        return URL::temporarySignedRoute('booking-payments.checkout', now()->addDay(), ['reference' => $order->reference]);
    }
}
