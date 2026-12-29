<?php

namespace App\Services;

use App\Models\Appointment;
use App\Models\BookingPaymentOrder;
use App\Models\BookingNotification;
use App\Models\AppointmentSlotLock;
use App\Models\BookingRequest;
use App\Models\Business;
use App\Models\Client;
use App\Models\Service;
use App\Support\BookingTime;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class BookingEngine
{
    public function __construct(
        private AppointmentAvailabilityService $availability,
        private PlanEntitlements $entitlements,
    ) {}

    public function services(Business $business): Collection
    {
        return $business->services()
            ->with('professionals')
            ->where('is_active', true)
            ->orderBy('name')
            ->get();
    }

    public function service(Business $business, ?int $serviceId): ?Service
    {
        return $serviceId
            ? $business->services()->where('is_active', true)->find($serviceId)
            : null;
    }

    public function professionalsForService(Business $business, ?Service $service): Collection
    {
        if (! $service) {
            return collect();
        }

        $assignedIds = $service->professionals()->pluck('professionals.id');

        return $business->professionals()
            ->where('is_active', true)
            ->when($assignedIds->isNotEmpty(), fn ($query) => $query->whereIn('id', $assignedIds))
            ->orderBy('name')
            ->get();
    }

    public function professionalOptionsByService(Business $business, Collection $services): array
    {
        $activeProfessionals = $business->professionals()
            ->where('is_active', true)
            ->orderBy('name')
            ->get(['id', 'name']);

        return $services
            ->mapWithKeys(function (Service $service) use ($activeProfessionals): array {
                $assignedProfessionals = $service->professionals
                    ->where('is_active', true)
                    ->sortBy('name')
                    ->values()
                    ->map(fn ($professional): array => ['id' => $professional->id, 'name' => $professional->name]);

                $professionals = $assignedProfessionals->isNotEmpty()
                    ? $assignedProfessionals
                    : $activeProfessionals->map(fn ($professional): array => ['id' => $professional->id, 'name' => $professional->name]);

                return [$service->id => $professionals->values()->all()];
            })
            ->all();
    }

    public function availableSlots(Business $business, Service $service, int $professionalId, CarbonImmutable $date, ?int $resourceId = null): Collection
    {
        $date = BookingTime::fromStorage($date->toDateString(), $business->timezone);
        $settings = $business->settings()->firstOrCreate([]);
        $interval = $settings->slot_interval_minutes ?: 30;
        $schedule = $business->schedules()->whereNull('branch_id')->where('weekday', $date->dayOfWeekIso)->first();

        if ($schedule && ($schedule->is_closed || ! $schedule->opens_at || ! $schedule->closes_at)) {
            return collect();
        }

        $opensAt = $schedule?->opens_at ?? '08:00:00';
        $closesAt = $schedule?->closes_at ?? '18:00:00';
        $day = $date->toDateString();
        // Iterate wall-clock labels so a DST gap cannot shift the slot grid.
        $cursor = CarbonImmutable::parse($day.' '.$opensAt, 'UTC');
        $endOfDay = CarbonImmutable::parse($day.' '.$closesAt, 'UTC');
        $slots = collect();

        for (; $cursor->lt($endOfDay); $cursor = $cursor->addMinutes($interval)) {
            $start = BookingTime::slot($cursor->format('Y-m-d H:i:s'), $business->timezone);
            if (! $start) {
                continue;
            }

            $end = BookingTime::finish($start, $service->duration_minutes);
            if ($end->format('Y-m-d H:i:s') <= $endOfDay->format('Y-m-d H:i:s')
                && $this->availability->validate($business, $service, $start, $end, $professionalId, $resourceId) === []) {
                $slots->push($start);
            }
        }

        return $slots;
    }

    public function validateSlot(Business $business, Service $service, CarbonImmutable $startsAt, ?int $professionalId, ?int $resourceId = null, ?int $ignoreAppointmentId = null): array
    {
        $startsAt = $startsAt->setTimezone($business->timezone);

        return $this->availability->validate(
            $business,
            $service,
            $startsAt,
            BookingTime::finish($startsAt, $service->duration_minutes),
            $professionalId,
            $resourceId,
            $ignoreAppointmentId,
        );
    }

    public function alternativeSlots(Business $business, Service $service, int $professionalId, CarbonImmutable $date, ?int $resourceId = null, ?string $afterTime = null, int $limit = 3): Collection
    {
        return $this->availableSlots($business, $service, $professionalId, $date, $resourceId)
            ->when($afterTime, fn (Collection $slots): Collection => $slots->filter(fn (CarbonImmutable $slot): bool => $slot->format('H:i') !== $afterTime))
            ->take($limit)
            ->values();
    }

    public function createAppointment(Business $business, array $attributes, ?BookingPaymentOrder $paidOrder = null): Appointment
    {
        if (! $this->entitlements->can($business, 'appointment.create')) {
            throw ValidationException::withMessages(['plan' => 'Tu membresia no permite crear citas en este momento.']);
        }

        if (! $this->entitlements->hasCapacity($business, 'monthly_appointments')) {
            throw ValidationException::withMessages(['plan' => 'Alcanzaste el limite de citas mensuales de tu membresia.']);
        }

        return DB::transaction(function () use ($business, $attributes, $paidOrder): Appointment {
            $business->newQuery()->whereKey($business->id)->lockForUpdate()->firstOrFail();
            $service = $business->services()->where('is_active', true)->findOrFail($attributes['service_id']);
            $startsAt = $attributes['starts_at'] instanceof DateTimeInterface
                ? BookingTime::fromInstant($attributes['starts_at'], $business->timezone)
                : BookingTime::fromStorage($attributes['starts_at'], $business->timezone);
            $endsAt = BookingTime::finish($startsAt, $service->duration_minutes);
            $professionalId = (int) $attributes['professional_id'];
            $resourceId = ($attributes['resource_id'] ?? null) ? (int) $attributes['resource_id'] : null;
            $clientId = ($attributes['client_id'] ?? null) ? (int) $attributes['client_id'] : null;
            $branchId = ($attributes['branch_id'] ?? null) ? (int) $attributes['branch_id'] : null;
            $sourceChannel = $attributes['source_channel'] ?? Appointment::SOURCE_INTERNAL;
            $idempotencyKey = $attributes['idempotency_key'] ?? $this->idempotencyKey($business, $attributes, $sourceChannel);

            if ($idempotencyKey) {
                $existingAppointment = $business->appointments()
                    ->where('idempotency_key', $idempotencyKey)
                    ->first();

                if ($existingAppointment) {
                    return $existingAppointment;
                }
            }

            $business->professionals()->where('is_active', true)->findOrFail($professionalId);

            if ($clientId) {
                $business->clients()->findOrFail($clientId);
            }

            if ($resourceId) {
                $business->resources()->where('is_active', true)->findOrFail($resourceId);
            }

            if ($branchId) {
                $business->branches()->where('is_active', true)->findOrFail($branchId);
            }

            [$occupiedFrom, $occupiedUntil] = $this->availability->occupied($service, $startsAt, $endsAt);
            $this->lockBookingScopes($business, $occupiedFrom, $occupiedUntil, $professionalId, $resourceId);

            $errors = $this->availability->validate($business, $service, $startsAt, $endsAt, $professionalId, $resourceId);

            if ($errors !== []) {
                throw ValidationException::withMessages([
                    'starts_at' => array_merge(
                        ['Ese horario acaba de ser reservado o ya no esta disponible.'],
                        $errors,
                    ),
                ]);
            }

            $appointment = $business->appointments()->create([
                'occupied_from' => $occupiedFrom->format('Y-m-d H:i:s'),
                'occupied_until' => $occupiedUntil->format('Y-m-d H:i:s'),
                'branch_id' => $branchId ?: $business->branches()->where('is_main', true)->value('id'),
                'client_id' => $clientId,
                'service_id' => $service->id,
                'professional_id' => $professionalId,
                'resource_id' => $resourceId,
                'starts_at' => $startsAt,
                'ends_at' => $endsAt,
                'status' => $attributes['status'] ?? 'scheduled',
                'agreed_price_minor' => $paidOrder?->total_minor ?? ($service->price_type === Service::PRICE_FIXED ? $service->price_cents : null),
                'agreed_currency' => $paidOrder?->currency ?? ($service->price_type === Service::PRICE_FIXED ? $business->currency : null),
                'source_channel' => $sourceChannel,
                'source_reference' => $attributes['source_reference'] ?? null,
                'idempotency_key' => $idempotencyKey,
                'source_metadata' => $attributes['source_metadata'] ?? null,
                'notes' => $attributes['notes'] ?? null,
            ]);
            app(GoogleCalendarSync::class)->record($appointment);

            if (in_array($sourceChannel, [Appointment::SOURCE_PUBLIC_BOOKING, Appointment::SOURCE_WHATSAPP], true)
                && ! isset($attributes['source_metadata']['booking_request_id'])) {
                BookingNotification::recordSchedule($business, $appointment, BookingNotification::REQUESTED);
            }

            return $appointment;
        });
    }

    public function createBookingRequest(Business $business, array $attributes): BookingRequest
    {
        if (! $this->entitlements->can($business, 'appointment.create')) {
            throw ValidationException::withMessages(['plan' => 'Tu membresia no permite recibir solicitudes de reserva en este momento.']);
        }

        return DB::transaction(function () use ($business, $attributes): BookingRequest {
            $service = $business->services()->where('is_active', true)->findOrFail($attributes['service_id']);
            $startsAt = $attributes['starts_at'] instanceof DateTimeInterface
                ? BookingTime::fromInstant($attributes['starts_at'], $business->timezone)
                : BookingTime::fromStorage($attributes['starts_at'], $business->timezone);
            $endsAt = BookingTime::finish($startsAt, $service->duration_minutes);
            $professionalId = (int) $attributes['professional_id'];
            $resourceId = ($attributes['resource_id'] ?? null) ? (int) $attributes['resource_id'] : null;
            $clientId = ($attributes['client_id'] ?? null) ? (int) $attributes['client_id'] : null;
            $branchId = ($attributes['branch_id'] ?? null) ? (int) $attributes['branch_id'] : null;
            $sourceChannel = $attributes['source_channel'] ?? Appointment::SOURCE_PUBLIC_BOOKING;
            $idempotencyKey = $attributes['idempotency_key'] ?? $this->idempotencyKey($business, $attributes, $sourceChannel);

            if ($idempotencyKey) {
                $existingRequest = $business->bookingRequests()
                    ->where('idempotency_key', $idempotencyKey)
                    ->first();

                if ($existingRequest) {
                    return $existingRequest;
                }
            }

            $business->professionals()->where('is_active', true)->findOrFail($professionalId);

            if ($clientId) {
                $business->clients()->findOrFail($clientId);
            }

            if ($resourceId) {
                $business->resources()->where('is_active', true)->findOrFail($resourceId);
            }

            if ($branchId) {
                $business->branches()->where('is_active', true)->findOrFail($branchId);
            }

            $errors = $this->availability->validate($business, $service, $startsAt, $endsAt, $professionalId, $resourceId);

            if ($errors !== []) {
                throw ValidationException::withMessages(['starts_at' => $errors]);
            }

            $bookingRequest = $business->bookingRequests()->create([
                'branch_id' => $branchId ?: $business->branches()->where('is_main', true)->value('id'),
                'client_id' => $clientId,
                'service_id' => $service->id,
                'professional_id' => $professionalId,
                'resource_id' => $resourceId,
                'starts_at' => $startsAt,
                'ends_at' => $endsAt,
                'status' => BookingRequest::STATUS_PENDING,
                'source_channel' => $sourceChannel,
                'source_reference' => $attributes['source_reference'] ?? null,
                'idempotency_key' => $idempotencyKey,
                'source_metadata' => $attributes['source_metadata'] ?? null,
                'notes' => $attributes['notes'] ?? null,
                'requested_at' => now(),
            ]);

            BookingNotification::recordSchedule($business, $bookingRequest, BookingNotification::REQUESTED);

            return $bookingRequest;
        });
    }

    public function approveBookingRequest(BookingRequest $bookingRequest, ?int $userId, ?string $notes = null): Appointment|BookingPaymentOrder
    {
        return DB::transaction(function () use ($bookingRequest, $userId, $notes): Appointment|BookingPaymentOrder {
            Business::whereKey($bookingRequest->business_id)->lockForUpdate()->firstOrFail();
            $lockedRequest = BookingRequest::query()
                ->with(['business', 'service'])
                ->whereKey($bookingRequest->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($lockedRequest->status !== BookingRequest::STATUS_PENDING) {
                throw ValidationException::withMessages(['booking_request' => 'Esta solicitud ya fue gestionada.']);
            }

            if (($lockedRequest->source_metadata['alternative_proposal']['status'] ?? null) === 'expired'
                && $lockedRequest->localStart($lockedRequest->business->timezone)->isPast()) {
                throw ValidationException::withMessages(['starts_at' => 'Elige un nuevo horario para esta solicitud.']);
            }

            $result = app(BookingPayments::class)->start($lockedRequest->business, [
                'branch_id' => $lockedRequest->branch_id,
                'client_id' => $lockedRequest->client_id,
                'service_id' => $lockedRequest->service_id,
                'professional_id' => $lockedRequest->professional_id,
                'resource_id' => $lockedRequest->resource_id,
                'starts_at' => $lockedRequest->localStart($lockedRequest->business->timezone),
                'status' => Appointment::STATUS_CONFIRMED,
                'source_channel' => $lockedRequest->source_channel,
                'source_reference' => 'booking_request:'.$lockedRequest->id,
                'source_metadata' => [
                    ...($lockedRequest->source_metadata ?? []),
                    'booking_request_id' => $lockedRequest->id,
                ],
                'notes' => $lockedRequest->notes,
            ], $lockedRequest);

            if ($result instanceof BookingPaymentOrder) {
                $lockedRequest->update([
                    'status' => BookingRequest::STATUS_AWAITING_PAYMENT,
                    'decided_at' => now(),
                    'decided_by' => $userId,
                    'decision_notes' => $notes,
                ]);

                return $result;
            }
            $appointment = $result;

            $lockedRequest->update([
                'appointment_id' => $appointment->id,
                'status' => BookingRequest::STATUS_ACCEPTED,
                'decided_at' => now(),
                'decided_by' => $userId,
                'decision_notes' => $notes,
            ]);

            return $appointment;
        });
    }

    public function rejectBookingRequest(BookingRequest $bookingRequest, int $userId, ?string $notes = null): BookingRequest
    {
        return DB::transaction(function () use ($bookingRequest, $userId, $notes): BookingRequest {
            $lockedRequest = BookingRequest::query()
                ->whereKey($bookingRequest->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($lockedRequest->status !== BookingRequest::STATUS_PENDING) {
                throw ValidationException::withMessages(['booking_request' => 'Esta solicitud ya fue gestionada.']);
            }

            $lockedRequest->update([
                'status' => BookingRequest::STATUS_REJECTED,
                'decided_at' => now(),
                'decided_by' => $userId,
                'decision_notes' => $notes,
            ]);

            return $lockedRequest->refresh();
        });
    }

    public function updateAppointment(Appointment $appointment, array $attributes): Appointment
    {
        return DB::transaction(function () use ($appointment, $attributes): Appointment {
            Business::whereKey($appointment->business_id)->lockForUpdate()->firstOrFail();
            $lockedAppointment = Appointment::query()
                ->with(['business', 'service'])
                ->whereKey($appointment->id)
                ->lockForUpdate()
                ->firstOrFail();

            $business = $lockedAppointment->business;
            $service = $business->services()->where('is_active', true)->findOrFail($attributes['service_id'] ?? $lockedAppointment->service_id);
            $startsAt = $attributes['starts_at'] instanceof DateTimeInterface
                ? BookingTime::fromInstant($attributes['starts_at'], $business->timezone)
                : BookingTime::fromStorage($attributes['starts_at'], $business->timezone);
            $endsAt = BookingTime::finish($startsAt, $service->duration_minutes);
            $professionalId = (int) ($attributes['professional_id'] ?? $lockedAppointment->professional_id);
            $resourceId = ($attributes['resource_id'] ?? null) ? (int) $attributes['resource_id'] : null;
            $status = $attributes['status'] ?? $lockedAppointment->status;

            $business->professionals()->where('is_active', true)->findOrFail($professionalId);

            if ($attributes['client_id'] ?? null) {
                $business->clients()->findOrFail($attributes['client_id']);
            }

            if ($resourceId) {
                $business->resources()->where('is_active', true)->findOrFail($resourceId);
            }

            if ($attributes['branch_id'] ?? null) {
                $business->branches()->where('is_active', true)->findOrFail($attributes['branch_id']);
            }

            if (in_array($status, [Appointment::STATUS_SCHEDULED, Appointment::STATUS_CONFIRMED], true)) {
                [$occupiedFrom, $occupiedUntil] = $this->availability->occupied($service, $startsAt, $endsAt);
                $this->lockBookingScopes($business, $occupiedFrom, $occupiedUntil, $professionalId, $resourceId);

                $errors = $this->availability->validate(
                    $business,
                    $service,
                    $startsAt,
                    $endsAt,
                    $professionalId,
                    $resourceId,
                    $lockedAppointment->id,
                );

                if ($errors !== []) {
                    throw ValidationException::withMessages(['starts_at' => $errors]);
                }
            }

            $wasCancelled = $lockedAppointment->status === Appointment::STATUS_CANCELLED;
            $lockedAppointment->fill([
                'occupied_from' => isset($occupiedFrom) ? $occupiedFrom->format('Y-m-d H:i:s') : $lockedAppointment->occupied_from,
                'occupied_until' => isset($occupiedUntil) ? $occupiedUntil->format('Y-m-d H:i:s') : $lockedAppointment->occupied_until,
                'branch_id' => $attributes['branch_id'] ?? $lockedAppointment->branch_id,
                'client_id' => $attributes['client_id'] ?? $lockedAppointment->client_id,
                'service_id' => $service->id,
                'professional_id' => $professionalId,
                'resource_id' => $resourceId,
                'starts_at' => $startsAt,
                'ends_at' => $endsAt,
                'status' => $status,
                'source_metadata' => $attributes['source_metadata'] ?? $lockedAppointment->source_metadata,
                'notes' => $attributes['notes'] ?? $lockedAppointment->notes,
            ]);

            $scheduleChanged = $lockedAppointment->isDirty(['starts_at', 'ends_at']);
            $lockedAppointment->save();
            app(GoogleCalendarSync::class)->record($lockedAppointment);

            if (! $wasCancelled && $status === Appointment::STATUS_CANCELLED) {
                BookingNotification::recordSchedule($business, $lockedAppointment, BookingNotification::CANCELLED);
            } elseif ($scheduleChanged && in_array($status, [Appointment::STATUS_SCHEDULED, Appointment::STATUS_CONFIRMED], true)) {
                BookingNotification::recordSchedule($business, $lockedAppointment, BookingNotification::RESCHEDULED);
            }

            return $lockedAppointment->refresh();
        });
    }

    public function archiveAppointment(Appointment $appointment): bool
    {
        return DB::transaction(function () use ($appointment): bool {
            $locked = Appointment::query()->whereKey($appointment->id)->lockForUpdate()->first();
            if (! $locked) {
                return false;
            }

            $cancelled = in_array($locked->status, [Appointment::STATUS_SCHEDULED, Appointment::STATUS_CONFIRMED], true);
            if ($cancelled) {
                BookingNotification::recordSchedule($locked->business, $locked, BookingNotification::CANCELLED);
            }
            $locked->delete();
            app(GoogleCalendarSync::class)->record($locked);

            return $cancelled;
        });
    }

    public function findOrCreateClient(Business $business, array $attributes): Client
    {
        $query = $business->clients();

        if ($attributes['client_email'] ?? null) {
            $client = (clone $query)->where('email', $attributes['client_email'])->first();
        } elseif ($attributes['client_phone'] ?? null) {
            $client = (clone $query)->where('phone', $attributes['client_phone'])->first();
        } else {
            $client = null;
        }

        return $client ?: $business->clients()->create([
            'name' => $attributes['client_name'],
            'email' => $attributes['client_email'] ?? null,
            'phone' => $attributes['client_phone'] ?? null,
            'is_active' => true,
        ]);
    }

    private function lockBookingScopes(Business $business, CarbonImmutable $startsAt, CarbonImmutable $endsAt, int $professionalId, ?int $resourceId): void
    {
        $days = [];
        for ($day = $startsAt->startOfDay(); $day->lt($endsAt); $day = $day->addDay()) {
            $days[] = $day;
        }

        collect([
            ['scope' => 'professional', 'scope_id' => $professionalId],
            $resourceId ? ['scope' => 'resource', 'scope_id' => $resourceId] : null,
        ])
            ->filter()
            ->flatMap(fn (array $scope): array => array_map(fn (CarbonImmutable $day): array => [
                ...$scope,
                'date' => $day->toDateString(),
                'lock_key' => $this->lockKey($business, $day, $scope['scope'], $scope['scope_id']),
            ], $days))
            ->sortBy('lock_key')
            ->each(function (array $scope) use ($business): void {
                $lock = AppointmentSlotLock::query()->createOrFirst(
                    ['lock_key' => $scope['lock_key']],
                    [
                        'business_id' => $business->id,
                        'lock_date' => $scope['date'],
                        'scope' => $scope['scope'],
                        'scope_id' => $scope['scope_id'],
                    ],
                );

                AppointmentSlotLock::whereKey($lock->id)->lockForUpdate()->first();
            });
    }

    private function lockKey(Business $business, CarbonImmutable $startsAt, string $scope, int $scopeId): string
    {
        return implode(':', [
            'business',
            $business->id,
            $startsAt->toDateString(),
            $scope,
            $scopeId,
        ]);
    }

    private function idempotencyKey(Business $business, array $attributes, string $sourceChannel): ?string
    {
        if (empty($attributes['source_reference']) || $sourceChannel === Appointment::SOURCE_INTERNAL) {
            return null;
        }

        return hash('sha256', implode('|', [
            $business->id,
            $sourceChannel,
            $attributes['source_reference'],
        ]));
    }
}
