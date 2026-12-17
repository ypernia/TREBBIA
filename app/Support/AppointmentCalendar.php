<?php

namespace App\Support;

use App\Models\Appointment;
use App\Models\Business;
use Illuminate\Support\Facades\URL;

final class AppointmentCalendar
{
    public static function canExport(Appointment $appointment): bool
    {
        return $appointment->status === Appointment::STATUS_CONFIRMED && ! $appointment->trashed()
            && ! ($appointment->source_metadata['simulated'] ?? false);
    }

    public static function link(Business $business, Appointment $appointment, bool $download = false): string
    {
        return URL::temporarySignedRoute(
            $download ? 'public-booking.calendar.download' : 'public-booking.calendar.show',
            $appointment->localEnd($business->timezone)->addDays(7),
            ['business' => $business->slug, 'appointment' => $appointment->id],
        );
    }

    public static function googleUrl(Business $business, Appointment $appointment): string
    {
        $range = self::utc($appointment, $business);

        return 'https://calendar.google.com/calendar/render?'.http_build_query([
            'action' => 'TEMPLATE',
            'text' => 'Cita programada',
            'dates' => implode('/', $range),
            'ctz' => $business->timezone,
        ], '', '&', PHP_QUERY_RFC3986);
    }

    public static function ics(Business $business, Appointment $appointment): string
    {
        [$start, $end] = self::utc($appointment, $business);
        $uid = hash('sha256', $business->id.':'.$appointment->id);
        $stamp = $appointment->updated_at->copy()->utc()->format('Ymd\THis\Z');

        return implode("\r\n", [
            'BEGIN:VCALENDAR',
            'VERSION:2.0',
            'PRODID:-//TREBBIA//Reservas//ES',
            'CALSCALE:GREGORIAN',
            'BEGIN:VEVENT',
            'UID:'.substr($uid, 0, 32).'@trebbia.app',
            'DTSTAMP:'.$stamp,
            'DTSTART:'.$start,
            'DTEND:'.$end,
            'SUMMARY:Cita programada',
            'CLASS:PRIVATE',
            'STATUS:CONFIRMED',
            'BEGIN:VALARM',
            'ACTION:DISPLAY',
            'DESCRIPTION:Cita programada',
            'TRIGGER:-PT15M',
            'END:VALARM',
            'END:VEVENT',
            'END:VCALENDAR',
            '',
        ]);
    }

    private static function utc(Appointment $appointment, Business $business): array
    {
        return [
            $appointment->localStart($business->timezone)->utc()->format('Ymd\THis\Z'),
            $appointment->localEnd($business->timezone)->utc()->format('Ymd\THis\Z'),
        ];
    }
}
