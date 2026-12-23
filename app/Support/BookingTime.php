<?php

namespace App\Support;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use DateTimeZone;
use Illuminate\Validation\ValidationException;

final class BookingTime
{
    public static function filterDate(mixed $value, CarbonImmutable $default): CarbonImmutable
    {
        if (! is_string($value) || ! preg_match('/^\d{4}-\d{2}-\d{2}$/D', $value)) {
            return $default;
        }
        [$year, $month, $day] = array_map('intval', explode('-', $value));

        return checkdate($month, $day, $year) ? $default->setDate($year, $month, $day) : $default;
    }

    // Agenda DATETIME fields store the business wall clock, without an offset.
    public static function fromStorage(string $value, string $zone): CarbonImmutable
    {
        return CarbonImmutable::parse($value, $zone)->setTimezone($zone);
    }

    public static function fromInstant(DateTimeInterface|string $value, string $zone): CarbonImmutable
    {
        return CarbonImmutable::parse($value, 'UTC')->setTimezone($zone);
    }

    public static function now(string $zone): CarbonImmutable
    {
        return CarbonImmutable::now($zone);
    }

    public static function local(string $date, string $time, string $zone, string $field = 'starts_at'): CarbonImmutable
    {
        $clock = $date.' '.(strlen($time) === 5 ? $time.':00' : $time);
        $choices = self::localChoices($clock, $zone);

        if (count($choices) !== 1) {
            throw ValidationException::withMessages([
                $field => 'Esta hora es inválida o se repite en la zona horaria del negocio. Elige otro horario.',
            ]);
        }

        return $choices[0];
    }

    public static function uniqueLocalTime(CarbonImmutable $time): bool
    {
        return count(self::localChoices($time->format('Y-m-d H:i:s'), $time->timezoneName)) === 1;
    }

    public static function slot(string $clock, string $zone): ?CarbonImmutable
    {
        $choices = self::localChoices($clock, $zone);

        return count($choices) === 1 ? $choices[0] : null;
    }

    public static function finish(CarbonImmutable $start, int $minutes): CarbonImmutable
    {
        return $start->utc()->addMinutes($minutes)->setTimezone($start->timezone);
    }

    private static function localChoices(string $clock, string $zone): array
    {
        try {
            $wall = CarbonImmutable::createFromFormat('!Y-m-d H:i:s', $clock, 'UTC');
        } catch (\InvalidArgumentException) {
            return [];
        }
        if (! $wall || $wall->format('Y-m-d H:i:s') !== $clock) {
            return [];
        }

        $timezone = new DateTimeZone($zone);
        $timestamp = $wall->getTimestamp();
        $transitions = $timezone->getTransitions($timestamp - 86400, $timestamp + 86400);
        $offsets = $transitions ? array_unique(array_column($transitions, 'offset')) : [$timezone->getOffset($wall)];
        $choices = [];
        foreach ($offsets as $offset) {
            $candidate = CarbonImmutable::createFromTimestamp($timestamp - $offset, $timezone);
            if ($candidate->format('Y-m-d H:i:s') === $clock) {
                $choices[] = $candidate;
            }
        }

        return $choices;
    }
}
