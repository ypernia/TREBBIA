<?php

namespace App\Http\Controllers;

use App\Models\Appointment;
use App\Models\BookingRequest;
use App\Services\BookingEngine;
use App\Support\BookingTime;
use App\Support\WorkCalendarAccess;
use Illuminate\Http\Request;

class WorkCalendarController extends Controller
{
    public function __invoke(Request $request, BookingEngine $booking)
    {
        $business = app('activeBusiness');
        $zone = $business->timezone;
        $today = BookingTime::now($zone)->startOfDay();
        $date = BookingTime::filterDate($request->query('date'), $today);
        $view = in_array($request->query('view'), ['day', 'week', 'month'], true) ? $request->query('view') : 'day';
        [$from, $until, $previous, $next] = match ($view) {
            'month' => [$date->startOfMonth(), $date->startOfMonth()->addMonth(), $date->startOfMonth()->subMonth(), $date->startOfMonth()->addMonth()],
            'week' => [$date->startOfWeek(), $date->startOfWeek()->addWeek(), $date->subWeek(), $date->addWeek()],
            default => [$date, $date->addDay(), $date->subDay(), $date->addDay()],
        };
        $manages = WorkCalendarAccess::manages($business);
        $profiles = WorkCalendarAccess::profiles($business, $request->user())->with('schedules')->orderBy('name')->get();
        abort_unless($manages || $profiles->isNotEmpty(), 403);
        $profile = $profiles->firstWhere('id', $request->integer('professional_id'));
        if (! $profile && $profiles->count() === 1) {
            $profile = $profiles->first();
        }
        $ids = $profile ? [$profile->id] : $profiles->modelKeys();
        $services = $booking->services($business);
        $service = $services->firstWhere('id', $request->integer('service_id'));
        $branches = $business->branches()->orderBy('name')->get();
        $branch = $branches->firstWhere('id', $request->integer('branch_id'));
        $labels = [
            'confirmed' => ['Confirmada', 'bg-green-100 text-green-900', 'check'],
            'pending' => ['Pendiente de aprobación', 'bg-yellow-100 text-yellow-900', 'clock'],
            'scheduled' => ['Programada', 'bg-yellow-100 text-yellow-900', 'calendar'],
            'reschedule' => ['Reprogramación pendiente', 'bg-orange-100 text-orange-900', 'clock'],
            'completed' => ['Finalizada', 'bg-blue-100 text-blue-900', 'check'],
            'cancelled' => ['Cancelada', 'bg-red-100 text-red-900', 'x'],
            'block' => ['Bloqueo', 'bg-purple-100 text-purple-900', 'calendar'],
            'break' => ['Descanso', 'bg-gray-100 text-gray-900', 'clock'],
        ];
        $status = $request->string('status')->toString();
        $showCancelled = $request->boolean('cancelled') || $status === 'cancelled';
        $appointments = $business->appointments()->whereIn('professional_id', $ids)
            ->whereRaw('COALESCE(occupied_from, starts_at) < ?', [$until->format('Y-m-d H:i:s')])
            ->whereRaw('COALESCE(occupied_until, ends_at) > ?', [$from->format('Y-m-d H:i:s')])
            ->with(['client', 'professional', 'service'])->get();
        $requests = $business->bookingRequests()->whereIn('professional_id', $ids)->where('status', BookingRequest::STATUS_PENDING)
            ->where('starts_at', '>=', $from)->where('starts_at', '<', $until)
            ->when($branch, fn ($query) => $query->where('branch_id', $branch->id))
            ->with(['client', 'professional', 'service'])->get();
        $blocks = $business->blockedTimes()->where('starts_at', '<', $until)->where('ends_at', '>', $from)
            ->where(fn ($query) => $query->whereIn('professional_id', $ids)
                ->orWhere(fn ($query) => $query->whereNull('professional_id')->whereNull('resource_id')))
            ->get();
        $breaks = $business->workBreaks()->where('is_active', true)->where(fn ($query) => $query
            ->whereNull('professional_id')->orWhereIn('professional_id', $ids))->get();
        $days = [];
        $summary = [];
        for ($day = $from; $day->lt($until); $day = $day->addDay()) {
            $key = $day->toDateString();
            $dayOccupied = $appointments->filter(fn ($item) => ($item->occupied_from ?? $item->getRawOriginal('starts_at')) < $day->addDay()->format('Y-m-d H:i:s')
                && ($item->occupied_until ?? $item->getRawOriginal('ends_at')) > $day->format('Y-m-d H:i:s'));
            $dayAppointments = $dayOccupied->filter(fn ($item) => $item->localStart($zone)->lt($day->addDay()) && $item->localEnd($zone)->gt($day));
            $dayRequests = $requests->filter(fn ($item) => $item->localStart($zone)->isSameDay($day));
            $dayBlocks = $blocks->filter(fn ($item) => $item->starts_at->format('Y-m-d H:i:s') < $day->addDay()->format('Y-m-d H:i:s')
                && $item->ends_at->format('Y-m-d H:i:s') > $day->format('Y-m-d H:i:s'));
            $dayBreaks = $breaks->where('weekday', $day->dayOfWeekIso);
            $events = collect();
            foreach ($dayAppointments as $item) {
                $type = in_array($item->status, ['confirmed', 'scheduled'], true) && $item->needsContactFollowUp() ? 'reschedule' : $item->status;
                if ((! $showCancelled && $type === 'cancelled') || ($service && $item->service_id !== $service->id)
                    || ($branch && $item->branch_id !== $branch->id)) {
                    continue;
                }
                $events->push(['type' => $type, 'time' => $item->localStart($zone)->format('H:i'), 'title' => $item->client?->name ?? 'Cita',
                    'detail' => $item->service?->name, 'model' => $item]);
            }
            foreach ($dayRequests as $item) {
                if (! $service || $item->service_id === $service->id) {
                    $type = ($item->source_metadata['alternative_proposal']['status'] ?? null) === 'proposed' ? 'reschedule' : 'pending';
                    $proposal = $item->source_metadata['alternative_proposal'] ?? [];
                    $detail = $item->service?->name;
                    if ($type === 'reschedule' && ! empty($proposal['proposed_starts_at'])) {
                        $detail = trim(($detail ? $detail.' · ' : '').'Propuesta '
                            .BookingTime::fromInstant($proposal['proposed_starts_at'], $zone)->format('d/m H:i'));
                    }
                    $events->push(['type' => $type, 'time' => $item->localStart($zone)->format('H:i'), 'title' => $item->client?->name ?? 'Solicitud',
                        'detail' => $detail, 'model' => $item]);
                }
            }
            foreach ($dayBlocks as $item) {
                $events->push(['type' => 'block', 'time' => $item->starts_at->format('H:i'), 'title' => $item->reason ?? 'Bloqueo', 'detail' => $item->ends_at->format('H:i')]);
            }
            foreach ($dayBreaks as $item) {
                $events->push(['type' => 'break', 'time' => substr($item->starts_at, 0, 5), 'title' => $item->label, 'detail' => substr($item->ends_at, 0, 5)]);
            }
            $days[$key] = $events->when(isset($labels[$status]), fn ($items) => $items->where('type', $status))->sortBy('time');
            if ($day->isSameDay($date)) {
                $summary = $this->summary($business, $day, $profiles->whereIn('id', $ids), $dayOccupied, $dayAppointments, $dayRequests, $dayBlocks, $dayBreaks);
            }
        }
        $slots = $profile && $service && $view === 'day'
            && $booking->professionalsForService($business, $service)->contains('id', $profile->id)
            ? $booking->availableSlots($business, $service, $profile->id, $date) : collect();

        return view('work-calendar.index', compact('business', 'date', 'today', 'view', 'previous', 'next', 'days', 'summary',
            'profiles', 'profile', 'services', 'service', 'branches', 'branch', 'labels', 'status', 'showCancelled', 'slots', 'manages'));
    }

    private function summary($business, $day, $profiles, $occupied, $appointments, $requests, $blocks, $breaks): array
    {
        $working = $rest = $busy = 0;
        $general = $business->schedules()->whereNull('branch_id')->where('weekday', $day->dayOfWeekIso)->first();
        foreach ($profiles as $profile) {
            $schedule = $profile->schedules->firstWhere('weekday', $day->dayOfWeekIso);
            if ($general?->is_closed || $schedule?->is_closed) {
                continue;
            }
            $start = max($general?->opens_at ?? '08:00:00', $schedule?->starts_at ?? '00:00:00');
            $end = min($general?->closes_at ?? '18:00:00', $schedule?->ends_at ?? '23:59:59');
            $intervals = $breaks->filter(fn ($item) => ! $item->professional_id || $item->professional_id === $profile->id)
                ->map(fn ($item) => [$day->toDateString().' '.$item->starts_at, $day->toDateString().' '.$item->ends_at]);
            $unavailable = $intervals->concat($blocks->filter(fn ($item) => ! $item->professional_id || $item->professional_id === $profile->id)
                ->map(fn ($item) => [$item->getRawOriginal('starts_at'), $item->getRawOriginal('ends_at')]));
            $reserved = $occupied->where('professional_id', $profile->id)->whereIn('status', ['confirmed', 'scheduled', 'completed'])
                ->map(fn ($item) => [$item->occupied_from ?? $item->getRawOriginal('starts_at'), $item->occupied_until ?? $item->getRawOriginal('ends_at')]);
            for ($minute = $day->setTimeFromTimeString($start); $minute->format('H:i:s') < $end && $minute->isSameDay($day); $minute = $minute->addRealMinute()) {
                $clock = $minute->format('Y-m-d H:i:s');
                $contains = fn ($pair) => $pair[0] <= $clock && $pair[1] > $clock;
                $rest += (int) $intervals->contains($contains);
                if (! $unavailable->contains($contains)) {
                    $working++;
                    $busy += (int) $reserved->contains($contains);
                }
            }
        }

        return [
            'Confirmadas' => $appointments->where('status', 'confirmed')->count(),
            'Pendientes' => $requests->count(),
            'Finalizadas' => $appointments->where('status', 'completed')->count(),
            'Minutos libres' => $working - $busy,
            'Minutos de descanso' => $rest,
            'Ocupación' => ($working ? round(100 * $busy / $working) : 0).' %',
        ];
    }
}
