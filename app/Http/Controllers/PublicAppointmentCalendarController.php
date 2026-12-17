<?php

namespace App\Http\Controllers;

use App\Models\Appointment;
use App\Models\Business;
use App\Support\AppointmentCalendar;
use Illuminate\Http\Response;

class PublicAppointmentCalendarController extends Controller
{
    public function show(Business $business, int $appointment): Response
    {
        $appointment = $this->findAppointment($business, $appointment);
        $confirmed = AppointmentCalendar::canExport($appointment);

        return response()->view('public-booking.calendar', [
            'business' => $business,
            'appointment' => $appointment,
            'confirmed' => $confirmed,
        ], 200, ['Cache-Control' => 'private, no-store', 'Referrer-Policy' => 'no-referrer']);
    }

    public function download(Business $business, int $appointment): Response
    {
        $appointment = $this->findAppointment($business, $appointment);
        abort_unless(AppointmentCalendar::canExport($appointment), 404);

        return response(AppointmentCalendar::ics($business, $appointment), 200, [
            'Content-Type' => 'text/calendar; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="cita-trebbia.ics"',
            'Cache-Control' => 'private, no-store',
            'Referrer-Policy' => 'no-referrer',
        ]);
    }

    private function findAppointment(Business $business, int $appointment): Appointment
    {
        return $business->appointments()->withTrashed()->findOrFail($appointment);
    }
}
