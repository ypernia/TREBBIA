<?php

namespace App\Contracts;

use App\Models\BookingPaymentOrder;

interface BookingPaymentProvider
{
    public function checkoutUrl(BookingPaymentOrder $order): string;
}
