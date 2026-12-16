<?php

namespace App\Services;

use App\Models\Appointment;
use App\Models\BlockedTime;
use App\Models\Business;
use App\Models\Professional;
use App\Models\Resource;
use App\Models\Service;
use App\Support\BookingTime;
use Carbon\CarbonInterface;

class AppointmentAvailabilityService
{
    public function validate(Business $business, Service $service, CarbonInterface $startsAt, CarbonInterface $endsAt, ?int $professionalId, ?int $resourceId, ?int $ignoreAppointmentId = null): array
    {
        $startsAt = BookingTime::fromInstant($startsAt, $business->timezone);
        $endsAt = BookingTime::fromInstant($endsAt, $business->timezone);
        $errors = [];

        if (! BookingTime::uniqueLocalTime($startsAt) || ! BookingTime::uniqueLocalTime($endsAt)) {
            return ['La cita comienza o termina en una hora ambigua debido al cambio de horario.'];
        }

        if ($endsAt->lessThanOrEqualTo($startsAt)) {
            $errors[] = 'La hora final debe ser posterior a la hora inicial.';
        }

        if ($startsAt->diffInMinutes($endsAt) < $service->duration_minutes) {
            $errors[] = 'La cita no cubre la duracion configurada del servicio.';
        }

        if (! $this->isInsideBusinessSchedule($business, $startsAt, $endsAt)) {
            $errors[] = 'La cita queda fuera del horario general del negocio.';
        }

        $settings = $business->settings()->first();
        if ($settings && ($startsAt->minute % $settings->slot_interval_minutes) !== 0) {
            $errors[] = 'La hora inicial no coincide con el intervalo de agenda configurado.';
        }

        if ($settings && $settings->booking_notice_minutes > 0 && $startsAt->lessThan(BookingTime::finish(BookingTime::now($business->timezone), $settings->booking_notice_minutes))) {
            $errors[] = 'La cita no cumple el aviso minimo configurado para reservar.';
        }

        if ($professionalId && ! $this->professionalOffersService($business, $service, $professionalId)) {
            $errors[] = 'El profesional seleccionado no presta este servicio.';
        }

        if ($professionalId && ! $this->isInsideProfessionalSchedule($business, $professionalId, $startsAt, $endsAt)) {
            $errors[] = 'La cita queda fuera del horario del profesional.';
        }

        if ($professionalId && $this->overlaps($business, $startsAt, $endsAt, 'professional_id', $professionalId, $ignoreAppointmentId)) {
            $errors[] = 'El profesional ya tiene una cita en ese horario.';
        }

        if ($resourceId && Resource::whereKey($resourceId)->where('business_id', $business->id)->exists()
            && $this->overlaps($business, $startsAt, $endsAt, 'resource_id', $resourceId, $ignoreAppointmentId)) {
            $errors[] = 'El recurso ya esta reservado en ese horario.';
        }

        if ($this->hasBlockedTime($business, $startsAt, $endsAt, $professionalId, $resourceId)) {
            $errors[] = 'El horario esta bloqueado en la agenda.';
        }

        return $errors;
    }

    public function hasConflicts(Business $business, CarbonInterface $startsAt, CarbonInterface $endsAt, ?int $professionalId, ?int $resourceId, ?int $ignoreAppointmentId = null): bool
    {
        $startsAt = BookingTime::fromInstant($startsAt, $business->timezone);
        $endsAt = BookingTime::fromInstant($endsAt, $business->timezone);

        return ($professionalId && $this->overlaps($business, $startsAt, $endsAt, 'professional_id', $professionalId, $ignoreAppointmentId))
            || ($resourceId && $this->overlaps($business, $startsAt, $endsAt, 'resource_id', $resourceId, $ignoreAppointmentId));
    }

    private function professionalOffersService(Business $business, Service $service, int $professionalId): bool
    {
        $professional = Professional::query()
            ->where('business_id', $business->id)
            ->whereKey($professionalId)
            ->first();

        if (! $professional) {
            return false;
        }

        if (! $service->professionals()->exists()) {
            return true;
        }

        return $service->professionals()
            ->where('professionals.id', $professionalId)
            ->exists();
    }

    private function isInsideProfessionalSchedule(Business $business, int $professionalId, CarbonInterface $startsAt, CarbonInterface $endsAt): bool
    {
        $schedule = Professional::query()
            ->where('business_id', $business->id)
            ->whereKey($professionalId)
            ->first()
            ?->schedules()
            ->where('weekday', $startsAt->dayOfWeekIso)
            ->first();

        if (! $schedule) {
            return true;
        }

        if ($schedule->is_closed || ! $schedule->starts_at || ! $schedule->ends_at) {
            return false;
        }

        return $startsAt->isSameDay($endsAt) && $startsAt->format('H:i:s') >= $schedule->starts_at
            && $endsAt->format('H:i:s') <= $schedule->ends_at;
    }

    private function isInsideBusinessSchedule(Business $business, CarbonInterface $startsAt, CarbonInterface $endsAt): bool
    {
        $weekday = $startsAt->dayOfWeekIso;
        $schedule = $business->schedules()->where('weekday', $weekday)->first();

        if (! $schedule) {
            return true;
        }

        if ($schedule->is_closed || ! $schedule->opens_at || ! $schedule->closes_at) {
            return false;
        }

        return $startsAt->isSameDay($endsAt) && $startsAt->format('H:i:s') >= $schedule->opens_at
            && $endsAt->format('H:i:s') <= $schedule->closes_at;
    }

    private function overlaps(Business $business, CarbonInterface $startsAt, CarbonInterface $endsAt, string $column, int $id, ?int $ignoreAppointmentId): bool
    {
        return Appointment::query()
            ->where('business_id', $business->id)
            ->where($column, $id)
            ->whereNotIn('status', ['cancelled', 'completed'])
            ->when($ignoreAppointmentId, fn ($query) => $query->whereKeyNot($ignoreAppointmentId))
            ->where('starts_at', '<', $endsAt)
            ->where('ends_at', '>', $startsAt)
            ->exists();
    }

    private function hasBlockedTime(Business $business, CarbonInterface $startsAt, CarbonInterface $endsAt, ?int $professionalId, ?int $resourceId): bool
    {
        return BlockedTime::query()
            ->where('business_id', $business->id)
            ->where('starts_at', '<', $endsAt)
            ->where('ends_at', '>', $startsAt)
            ->where(function ($query) use ($professionalId, $resourceId): void {
                $query
                    ->where(function ($query): void {
                        $query->whereNull('professional_id')->whereNull('resource_id');
                    })
                    ->when($professionalId, fn ($query, int $id) => $query->orWhere('professional_id', $id))
                    ->when($resourceId, fn ($query, int $id) => $query->orWhere('resource_id', $id));
            })
            ->exists();
    }
}
