<?php

namespace App\Http\Controllers;

use App\Models\Appointment;
use App\Models\BookingRequest;
use App\Models\Service;
use App\Services\AppointmentAvailabilityService;
use App\Services\AppointmentNotificationService;
use App\Services\AlternativeSlotFinder;
use App\Services\BookingEngine;
use App\Support\BookingTime;
use App\Support\TimeInput;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;
use Illuminate\View\View;

class AppointmentController extends Controller
{
    public function __construct(
        private AppointmentAvailabilityService $availability,
        private BookingEngine $booking,
        private AlternativeSlotFinder $alternativeSlots,
        private AppointmentNotificationService $notifications,
    ) {}

    public function index(Request $request): View
    {
        $business = app('activeBusiness');
        $date = BookingTime::filterDate($request->query('date'), BookingTime::now($business->timezone)->startOfDay());
        if ($request->query('date') !== null && $request->query('date') !== $date->toDateString()) {
            session()->now('date_filter_warning', 'La fecha de Agenda no es válida. Selecciona otra fecha.');
        }
        $view = $request->input('view') === 'week' ? 'week' : 'day';
        $filters = [
            'professional_id' => $request->integer('professional_id') ?: null,
            'service_id' => $request->integer('service_id') ?: null,
            'status' => $request->input('status'),
        ];
        if ($business->pivot?->role === \App\Models\BusinessUser::ROLE_PROFESSIONAL) {
            $filters['professional_id'] = \App\Support\WorkCalendarAccess::profiles($business, $request->user())->value('id') ?? -1;
        }
        $weekStart = $date->startOfWeek();
        $weekEnd = $date->endOfWeek();

        $appointmentsQuery = $business->appointments()
            ->with(['client', 'professional', 'service', 'resource'])
            ->tap(fn (Builder $query) => $this->applyFilters($query, $filters));

        $appointments = $view === 'week'
            ? (clone $appointmentsQuery)->whereBetween('starts_at', [$weekStart, $weekEnd])->orderBy('starts_at')->get()
            : (clone $appointmentsQuery)->whereDate('starts_at', $date)->orderBy('starts_at')->get();
        $pendingBookingRequests = $business->bookingRequests()
            ->with(['client', 'professional', 'service', 'resource'])
            ->where('status', BookingRequest::STATUS_PENDING)
            ->where(fn (Builder $query) => $query
                ->where('starts_at', '>=', BookingTime::now($business->timezone))
                ->orWhere('source_metadata->alternative_proposal->status', 'expired'))
            ->tap(fn (Builder $query) => $this->applyFilters($query, $filters))
            ->orderBy('starts_at')
            ->take(8)
            ->get();
        $pendingBookingRequestAlternatives = $pendingBookingRequests
            ->mapWithKeys(fn (BookingRequest $bookingRequest): array => [
                $bookingRequest->id => $this->alternativeSlots->forBookingRequest($bookingRequest),
            ]);
        $pendingAppointments = $appointments->where('status', Appointment::STATUS_SCHEDULED)->count();
        $contactFollowUpAppointments = $business->appointments()
            ->with(['client', 'professional', 'service'])
            ->when($business->pivot?->role === \App\Models\BusinessUser::ROLE_PROFESSIONAL, fn ($query) => $query->where('professional_id', $filters['professional_id']))
            ->where('starts_at', '>=', now($business->timezone)->subDay())
            ->where(function (Builder $query): void {
                $query
                    ->where('source_metadata->reschedule_contact_pending', true)
                    ->orWhereIn('source_metadata->reschedule_contact_status', [
                        Appointment::CONTACT_PENDING,
                        Appointment::CONTACT_SENT,
                        Appointment::CONTACT_NO_RESPONSE,
                        Appointment::CONTACT_CALL_REQUIRED,
                    ]);
            })
            ->orderBy('starts_at')
            ->take(6)
            ->get();
        $attentionCount = $pendingBookingRequests->count() + $pendingAppointments + $contactFollowUpAppointments->count();
        $upcomingBlockedTimes = $business->blockedTimes()
            ->with(['professional', 'resource'])
            ->when($business->pivot?->role === \App\Models\BusinessUser::ROLE_PROFESSIONAL, fn ($query) => $query->where(fn ($scope) => $scope
                ->where('professional_id', $filters['professional_id'])
                ->orWhere(fn ($general) => $general->whereNull('professional_id')->whereNull('resource_id'))))
            ->where('ends_at', '>=', now($business->timezone))
            ->orderBy('starts_at')
            ->take(6)
            ->get();

        return view('appointments.index', [
            'business' => $business,
            'paymentHolds' => in_array($business->pivot?->role, ['owner', 'admin'], true)
                ? $business->bookingPaymentHolds()->where('status', 'active')->where('expires_at', '>', now('UTC'))
                    ->orderBy('expires_at')->limit(8)->get()
                : collect(),
            'date' => $date,
            'view' => $view,
            'filters' => $filters,
            'weekStart' => $weekStart,
            'weekDays' => collect(range(0, 6))->map(fn (int $days) => $weekStart->addDays($days)),
            'appointments' => $appointments,
            'appointmentsByDay' => $appointments->groupBy(fn (Appointment $appointment) => $appointment->starts_at->toDateString()),
            'pendingBookingRequests' => $pendingBookingRequests,
            'pendingBookingRequestAlternatives' => $pendingBookingRequestAlternatives,
            'upcomingBlockedTimes' => $upcomingBlockedTimes,
            'contactFollowUpAppointments' => $contactFollowUpAppointments,
            'agendaStatus' => [
                'attention_count' => $attentionCount,
                'pending_appointments' => $pendingAppointments,
                'contact_follow_ups' => $contactFollowUpAppointments->count(),
                'upcoming_blocks' => $upcomingBlockedTimes->count(),
                'title' => $attentionCount > 0 ? 'Requiere atencion' : 'Todo en orden',
                'message' => $attentionCount > 0
                    ? 'Hay solicitudes o citas pendientes que conviene revisar antes de continuar.'
                    : 'No hay pendientes visibles para esta vista.',
            ],
            'upcoming' => $business->appointments()
                ->with(['client', 'professional', 'service'])
                ->where('starts_at', '>=', BookingTime::now($business->timezone))
                ->tap(fn (Builder $query) => $this->applyFilters($query, $filters))
                ->orderBy('starts_at')
                ->take(8)
                ->get(),
            'professionals' => $business->professionals()->with('services')->where('is_active', true)->orderBy('name')->get(),
            'services' => $business->services()->where('is_active', true)->orderBy('name')->get(),
            'statuses' => $this->statuses(),
        ]);
    }

    public function create(Request $request): View
    {
        return view('appointments.form', $this->formData(new Appointment, $request));
    }

    public function store(Request $request): RedirectResponse
    {
        $attributes = $this->validated($request);

        $appointment = app(\App\Services\BookingPayments::class)->start(app('activeBusiness'), $attributes);

        if ($appointment instanceof \App\Models\BookingPaymentOrder) {
            return redirect()->route('agenda.index', ['date' => $attributes['starts_at']->toDateString()])
                ->with('status', 'Horario retenido. La cita espera el anticipo.');
        }

        if ($appointment->status === Appointment::STATUS_CONFIRMED) {
            $this->notifications->appointmentConfirmed($appointment);
        }

        return redirect()->route('agenda.index', ['date' => $attributes['starts_at']->toDateString()])
            ->with('status', 'Cita creada.');
    }

    public function edit(Appointment $appointment): View
    {
        $this->authorizeTenant($appointment);

        return view('appointments.form', $this->formData($appointment, request()));
    }

    public function update(Request $request, Appointment $appointment): RedirectResponse
    {
        $this->authorizeTenant($appointment);
        $attributes = $this->validated($request, $appointment);
        $previousStatus = $appointment->status;
        $previousSchedule = [
            'starts_at' => $appointment->localStart(app('activeBusiness')->timezone),
            'ends_at' => $appointment->localEnd(app('activeBusiness')->timezone),
        ];
        $appointment = $this->booking->updateAppointment($appointment, $attributes);
        $scheduleChanged = ! $previousSchedule['starts_at']->equalTo($appointment->localStart(app('activeBusiness')->timezone))
            || ! $previousSchedule['ends_at']->equalTo($appointment->localEnd(app('activeBusiness')->timezone));

        if ($appointment->status === Appointment::STATUS_CONFIRMED && $previousStatus !== Appointment::STATUS_CONFIRMED) {
            $this->notifications->appointmentConfirmed($appointment);
        }

        if ($appointment->status === Appointment::STATUS_CANCELLED && $previousStatus !== Appointment::STATUS_CANCELLED) {
            $this->notifications->appointmentCancelled($appointment);
        }

        if ($scheduleChanged && $appointment->status !== Appointment::STATUS_CANCELLED) {
            $this->notifications->appointmentRescheduled($appointment, $previousSchedule);
        }

        return redirect()->route('agenda.index', ['date' => $attributes['starts_at']->toDateString()])
            ->with('status', 'Cita actualizada.');
    }

    public function destroy(Appointment $appointment): RedirectResponse
    {
        $this->authorizeTenant($appointment);
        if ($this->booking->archiveAppointment($appointment)) {
            $this->notifications->appointmentCancelled($appointment);
        }

        return redirect()->route('agenda.index')->with('status', 'Cita archivada.');
    }

    private function formData(Appointment $appointment, Request $request): array
    {
        $business = app('activeBusiness');

        return [
            'appointment' => $appointment,
            'business' => $business,
            'clients' => $business->clients()->orderBy('name')->get(),
            'professionals' => $business->professionals()->where('is_active', true)->orderBy('name')->get(),
            'services' => $business->services()->where('is_active', true)->orderBy('name')->get(),
            'resources' => $business->resources()->where('is_active', true)->orderBy('name')->get(),
            'branches' => $business->branches()->where('is_active', true)->orderBy('name')->get(),
            'statuses' => $this->statuses(),
            'availabilityWarnings' => $this->availabilityWarnings($request, $appointment),
            'reminders' => $appointment->exists
                ? $appointment->reminders()->with('template')->latest('scheduled_for')->get()
                : collect(),
        ];
    }

    private function validated(Request $request, ?Appointment $appointment = null): array
    {
        $business = app('activeBusiness');

        $attributes = $request->validate([
            'client_id' => ['nullable', Rule::exists('clients', 'id')->where('business_id', $business->id)],
            'professional_id' => ['required', Rule::exists('professionals', 'id')->where('business_id', $business->id)],
            'service_id' => ['required', Rule::exists('services', 'id')->where('business_id', $business->id)],
            'resource_id' => ['nullable', Rule::exists('resources', 'id')->where('business_id', $business->id)],
            'branch_id' => ['nullable', Rule::exists('branches', 'id')->where('business_id', $business->id)],
            'date' => ['required', 'date_format:Y-m-d'],
            'starts_at' => ['required', TimeInput::VALIDATION_RULE],
            'status' => ['required', Rule::in(['scheduled', 'confirmed', 'cancelled', 'completed'])],
            'notes' => ['nullable', 'string', 'max:1200'],
        ], [
            'starts_at.required' => 'Indica la hora inicial de la cita.',
            'date.date_format' => 'Selecciona una fecha válida para la cita.',
            'starts_at.date_format' => 'La hora inicial debe ser valida, por ejemplo 09:00.',
        ], [
            'starts_at' => 'hora inicial',
            'date' => 'fecha',
            'professional_id' => 'profesional',
            'service_id' => 'servicio',
            'resource_id' => 'recurso',
            'branch_id' => 'sede',
        ]);

        $service = Service::where('business_id', $business->id)->findOrFail($attributes['service_id']);
        \App\Support\WorkCalendarAccess::authorizeProfessional($business, (int) $attributes['professional_id']);
        $startsAt = BookingTime::local($attributes['date'], TimeInput::normalize($attributes['starts_at']), $business->timezone);
        $endsAt = BookingTime::finish($startsAt, $service->duration_minutes);

        $errors = $this->availability->validate(
            $business,
            $service,
            $startsAt,
            $endsAt,
            (int) $attributes['professional_id'],
            ($attributes['resource_id'] ?? null) ? (int) $attributes['resource_id'] : null,
            $appointment?->id,
        );

        if ($errors !== [] && (! $appointment || in_array($attributes['status'], ['scheduled', 'confirmed'], true))) {
            validator([], [])->after(function (Validator $validator) use ($errors): void {
                foreach ($errors as $error) {
                    $validator->errors()->add('starts_at', $error);
                }
            })->validate();
        }

        return [
            'client_id' => $attributes['client_id'] ?? null,
            'professional_id' => $attributes['professional_id'],
            'service_id' => $attributes['service_id'],
            'resource_id' => $attributes['resource_id'] ?? null,
            'branch_id' => $attributes['branch_id'] ?? null,
            'starts_at' => $startsAt,
            'ends_at' => $endsAt,
            'status' => $attributes['status'],
            'notes' => $attributes['notes'] ?? null,
        ];
    }

    private function authorizeTenant(Appointment $appointment): void
    {
        abort_unless($appointment->business_id === app('activeBusiness')->id, 404);
        \App\Support\WorkCalendarAccess::authorizeProfessional(app('activeBusiness'), $appointment->professional_id);
    }

    private function applyFilters(Builder $query, array $filters): void
    {
        $query
            ->when($filters['professional_id'], fn (Builder $query, int $id) => $query->where('professional_id', $id))
            ->when($filters['service_id'], fn (Builder $query, int $id) => $query->where('service_id', $id))
            ->when($filters['status'], fn (Builder $query, string $status) => $query->where('status', $status));
    }

    private function availabilityWarnings(Request $request, Appointment $appointment): array
    {
        $business = app('activeBusiness');
        $serviceId = $request->old('service_id', $request->input('service_id', $appointment->service_id));
        $professionalId = $request->old('professional_id', $request->input('professional_id', $appointment->professional_id));
        $resourceId = $request->old('resource_id', $request->input('resource_id', $appointment->resource_id));
        $date = $request->old('date', $request->input('date', $appointment->exists ? $appointment->starts_at->format('Y-m-d') : null));
        $time = $request->old('starts_at', $request->input('starts_at', $appointment->exists ? $appointment->starts_at->format('H:i') : null));

        if (! $serviceId || ! $professionalId || ! $date || ! $time) {
            return [];
        }

        $service = Service::where('business_id', $business->id)->find($serviceId);

        if (! $service) {
            return [];
        }

        try {
            $startsAt = BookingTime::local($date, $time, $business->timezone);
        } catch (ValidationException $exception) {
            return $exception->errors()['starts_at'];
        }
        $endsAt = BookingTime::finish($startsAt, $service->duration_minutes);

        return $this->availability->validate(
            $business,
            $service,
            $startsAt,
            $endsAt,
            (int) $professionalId,
            $resourceId ? (int) $resourceId : null,
            $appointment->id,
        );
    }

    private function statuses(): array
    {
        return [
            'scheduled' => 'Programada',
            'confirmed' => 'Confirmada',
            'cancelled' => 'Cancelada',
            'completed' => 'Completada',
        ];
    }
}
