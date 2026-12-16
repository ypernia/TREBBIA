<?php

namespace App\Models\Concerns;

use App\Support\BookingTime;
use Carbon\CarbonImmutable;

trait HasLocalBookingTimes
{
    public function localStart(string $zone): CarbonImmutable
    {
        return BookingTime::fromStorage($this->getRawOriginal('starts_at'), $zone);
    }

    public function localEnd(string $zone): CarbonImmutable
    {
        return BookingTime::fromStorage($this->getRawOriginal('ends_at'), $zone);
    }
}
