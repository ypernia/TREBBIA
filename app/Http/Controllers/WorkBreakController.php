<?php

namespace App\Http\Controllers;

use App\Models\Appointment;
use App\Models\Professional;
use App\Models\WorkBreak;
use App\Support\BookingTime;
use App\Support\TimeInput;
use App\Support\WorkCalendarAccess;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class WorkBreakController extends Controller
{
    public function index(Request $request)
    {
        $business = app('activeBusiness');
        $profiles = WorkCalendarAccess::profiles($business, $request->user())->with('schedules')->orderBy('name')->get();
        abort_unless(WorkCalendarAccess::manages($business) || $profiles->isNotEmpty(), 403);

        $preview = session('work_break_preview');

        return view('work-calendar.breaks', [
            'business' => $business, 'manages' => WorkCalendarAccess::manages($business),
            'profiles' => $profiles,
            'breaks' => $business->workBreaks()->with('professional')
                ->when(! WorkCalendarAccess::manages($business), fn ($query) => $query->where(fn ($query) => $query
                    ->whereNull('professional_id')->orWhereIn('professional_id', $profiles->modelKeys())))
                ->orderBy('weekday')->orderBy('starts_at')->paginate(14),
            'preview' => ($preview['business_id'] ?? null) === $business->id ? $preview : null,
        ]);
    }

    public function save(Request $request, ?WorkBreak $workBreak = null)
    {
        $business = app('activeBusiness');
        if ($workBreak?->exists) {
            $this->authorizeBreak($request, $workBreak);
        }
        $data = $request->validate([
            'professional_id' => 'nullable|integer',
            'weekdays' => 'required|array|min:1|max:7',
            'weekdays.*' => 'required|integer|between:1,7|distinct',
            'starts_at' => ['required', TimeInput::VALIDATION_RULE],
            'ends_at' => ['required', TimeInput::VALIDATION_RULE],
            'label' => 'required|string|max:80',
            'is_active' => 'required|boolean',
        ]);
        $professional = $data['professional_id'] ?? null;
        abort_unless($professional
            ? WorkCalendarAccess::profiles($business, $request->user())->whereKey($professional)->exists()
            : WorkCalendarAccess::manages($business), 403);
        $start = TimeInput::normalize($data['starts_at']).':00';
        $end = TimeInput::normalize($data['ends_at']).':00';
        if ($start >= $end) {
            throw ValidationException::withMessages(['ends_at' => 'La hora final debe ser posterior a la inicial.']);
        }
        if ($request->boolean('copy')) {
            $workBreak = null;
        }
        if ($workBreak?->exists && count($data['weekdays']) !== 1) {
            throw ValidationException::withMessages(['weekdays' => 'Selecciona un solo día al editar un descanso.']);
        }

        return DB::transaction(function () use ($request, $business, $professional, $data, $start, $end, $workBreak) {
            $business->newQuery()->whereKey($business->id)->lockForUpdate()->firstOrFail();
            $impact = collect();
            if ($data['is_active']) {
                $now = BookingTime::now($business->timezone);
                $impact = $business->appointments()->whereIn('status', [Appointment::STATUS_SCHEDULED, Appointment::STATUS_CONFIRMED])
                    ->where('ends_at', '>', $now)->when($professional, fn ($query) => $query->where('professional_id', $professional))
                    ->orderBy('starts_at')->get()->filter(function (Appointment $appointment) use ($business, $data, $start, $end) {
                        $from = BookingTime::fromStorage($appointment->occupied_from ?? $appointment->getRawOriginal('starts_at'), $business->timezone);
                        $until = BookingTime::fromStorage($appointment->occupied_until ?? $appointment->getRawOriginal('ends_at'), $business->timezone);
                        for ($day = $from->startOfDay(); $day->lt($until); $day = $day->addDay()) {
                            if (in_array($day->dayOfWeekIso, array_map('intval', $data['weekdays']), true)
                                && $day->toDateString().' '.$start < $until->format('Y-m-d H:i:s')
                                && $day->toDateString().' '.$end > $from->format('Y-m-d H:i:s')) {
                                return true;
                            }
                        }

                        return false;
                    })->map(fn ($appointment) => ['id' => $appointment->id, 'date' => $appointment->starts_at->format('d/m/Y H:i')])->values();
            }
            $stamp = hash('sha256', json_encode([
                $business->id, $workBreak?->id, (int) $professional, array_map('intval', $data['weekdays']),
                $start, $end, $data['label'], (bool) $data['is_active'], $impact,
            ], JSON_THROW_ON_ERROR));
            if ($impact->isNotEmpty() && $request->input('confirm') !== $stamp) {
                return to_route('work-breaks.index')->with('work_break_preview', [
                    'business_id' => $business->id, 'id' => $workBreak?->id, 'data' => $data, 'appointments' => $impact->all(), 'stamp' => $stamp,
                ]);
            }
            foreach ($data['weekdays'] as $weekday) {
                $values = ['professional_id' => $professional, 'weekday' => $weekday, 'starts_at' => $start,
                    'ends_at' => $end, 'label' => $data['label'], 'is_active' => $data['is_active']];
                if ($workBreak?->exists) {
                    $workBreak->update($values);
                } else {
                    $business->workBreaks()->firstOrCreate($values);
                }
            }

            return to_route('work-breaks.index')->with('status', 'Disponibilidad actualizada.');
        }, 3);
    }

    public function destroy(Request $request, WorkBreak $workBreak)
    {
        $this->authorizeBreak($request, $workBreak);
        $workBreak->delete();

        return to_route('work-breaks.index')->with('status', 'Descanso eliminado.');
    }

    public function schedule(Request $request, Professional $professional)
    {
        $business = app('activeBusiness');
        abort_unless(WorkCalendarAccess::profiles($business, $request->user())->whereKey($professional->id)->exists(), 404);
        $rules = ['schedule' => 'required|array|size:7'];
        foreach (range(1, 7) as $day) {
            $rules["schedule.{$day}.mode"] = 'required|in:inherit,open,closed';
            $rules["schedule.{$day}.starts_at"] = ["required_if:schedule.{$day}.mode,open", 'nullable', TimeInput::VALIDATION_RULE];
            $rules["schedule.{$day}.ends_at"] = ["required_if:schedule.{$day}.mode,open", 'nullable', TimeInput::VALIDATION_RULE];
        }
        $schedule = $request->validate($rules)['schedule'];
        foreach ($schedule as $day => $row) {
            if ($row['mode'] === 'open' && TimeInput::normalize($row['starts_at']) >= TimeInput::normalize($row['ends_at'])) {
                throw ValidationException::withMessages(['schedule' => "En el día {$day} la hora final debe ser posterior a la inicial."]);
            }
        }
        DB::transaction(function () use ($business, $professional, $schedule): void {
            $business->newQuery()->whereKey($business->id)->lockForUpdate()->firstOrFail();
            foreach ($schedule as $day => $row) {
                if ($row['mode'] === 'inherit') {
                    $professional->schedules()->where('weekday', $day)->delete();
                } else {
                    $open = $row['mode'] === 'open';
                    $professional->schedules()->updateOrCreate(['weekday' => $day], [
                        'business_id' => $business->id, 'starts_at' => $open ? TimeInput::normalize($row['starts_at']) : null,
                        'ends_at' => $open ? TimeInput::normalize($row['ends_at']) : null, 'is_closed' => ! $open,
                    ]);
                }
            }
        }, 3);

        return to_route('work-breaks.index')->with('status', 'Horario profesional actualizado.');
    }

    private function authorizeBreak(Request $request, WorkBreak $workBreak): void
    {
        $business = app('activeBusiness');
        abort_unless($workBreak->business_id === $business->id, 404);
        abort_unless(WorkCalendarAccess::manages($business)
            || ($workBreak->professional_id && WorkCalendarAccess::profiles($business, $request->user())->whereKey($workBreak->professional_id)->exists()), 403);
    }
}
