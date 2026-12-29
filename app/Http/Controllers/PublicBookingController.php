<?php

namespace App\Http\Controllers;

use App\Models\BookingPaymentOrder;
use App\Services\BookingPayments;

use App\Models\Appointment;
use App\Models\BookingNotification;
use App\Models\BookingRequest;
use App\Models\Business;
use App\Services\AppointmentNotificationService;
use App\Services\BookingEngine;
use App\Services\BookingProposalExpiry;
use App\Services\PublicBookingNotifier;
use App\Services\SubscriptionManager;
use App\Support\BookingTime;
use App\Support\TimeInput;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\URL;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class PublicBookingController extends Controller
{
    public function __construct(
        private BookingEngine $booking,
        private PublicBookingNotifier $notifier,
    ) {}

    public function show(Request $request, Business $business): View
    {
        abort_unless($this->publicBookingEnabled($business), 404);

        $settings = $business->settings()->firstOrCreate([]);
        $services = $this->booking->services($business);
        $selectedService = $this->booking->service($business, $request->integer('service_id') ?: null);
        $professionals = $this->booking->professionalsForService($business, $selectedService);
        $selectedProfessional = $professionals->firstWhere('id', $request->integer('professional_id'));
        $date = BookingTime::filterDate($request->query('date'), BookingTime::now($business->timezone)->addDay()->startOfDay());
        $invalidDate = $request->query('date') !== null && $request->query('date') !== $date->toDateString();

        return view('public-booking.show', [
            'business' => $business,
            'settings' => $settings,
            'services' => $services,
            'selectedService' => $selectedService,
            'professionals' => $professionals,
            'professionalOptionsByService' => $this->booking->professionalOptionsByService($business, $services),
            'selectedProfessional' => $selectedProfessional,
            'date' => $date,
            'invalidDate' => $invalidDate,
            'availableSlots' => ! $invalidDate && $selectedService && $selectedProfessional
                ? $this->booking->availableSlots($business, $selectedService, $selectedProfessional->id, $date)
                : collect(),
            'bookingAlternatives' => session('booking_alternatives', []),
        ]);
    }

    public function store(Request $request, Business $business): RedirectResponse
    {
        abort_unless($this->publicBookingEnabled($business), 404);

        $attributes = $request->validate([
            'service_id' => ['required', Rule::exists('services', 'id')->where('business_id', $business->id)->where('is_active', true)],
            'professional_id' => ['required', Rule::exists('professionals', 'id')->where('business_id', $business->id)->where('is_active', true)],
            'date' => ['required', 'date_format:Y-m-d'],
            'starts_at' => ['required', TimeInput::VALIDATION_RULE],
            'client_name' => ['required', 'string', 'max:140'],
            'client_email' => ['nullable', 'email', 'max:180'],
            'client_phone' => ['nullable', 'string', 'max:60'],
            'notes' => ['nullable', 'string', 'max:800'],
        ], [
            'date.required' => 'Selecciona la fecha de tu cita.',
            'date.date_format' => 'Selecciona una fecha válida para tu cita.',
            'starts_at.required' => 'Selecciona un horario disponible.',
            'starts_at.date_format' => 'El horario seleccionado debe ser valido, por ejemplo 09:00.',
            'client_name.required' => 'Indica tu nombre para reservar.',
        ], [
            'starts_at' => 'horario',
            'client_name' => 'nombre',
            'client_email' => 'correo',
            'client_phone' => 'telefono',
            'service_id' => 'servicio',
            'professional_id' => 'profesional',
            'date' => 'fecha',
        ]);

        $service = $business->services()->where('is_active', true)->findOrFail($attributes['service_id']);
        $attributes['starts_at'] = TimeInput::normalize($attributes['starts_at']);
        $startsAt = BookingTime::local($attributes['date'], $attributes['starts_at'], $business->timezone);
        $client = $this->booking->findOrCreateClient($business, $attributes);
        $settings = $business->settings()->firstOrCreate([]);
        $requiresConfirmation = (bool) ($settings->public_booking_settings['require_manual_confirmation'] ?? true);

        try {
            if ($requiresConfirmation) {
                $bookingRequest = $this->booking->createBookingRequest($business, [
                    'client_id' => $client->id,
                    'service_id' => $service->id,
                    'professional_id' => $attributes['professional_id'],
                    'starts_at' => $startsAt,
                    'source_channel' => Appointment::SOURCE_PUBLIC_BOOKING,
                    'source_reference' => $this->publicSourceReference($business, $attributes),
                    'source_metadata' => [
                        'client_email' => $attributes['client_email'] ?? null,
                        'client_phone' => $attributes['client_phone'] ?? null,
                    ],
                    'notes' => $attributes['notes'] ?? null,
                ]);

                $this->notifier->notify($business, $bookingRequest, true);

                return redirect()->to(URL::temporarySignedRoute('public-booking.request-confirmation', now()->addHour(), [
                    'business' => $business->slug,
                    'bookingRequest' => $bookingRequest->id,
                ]));
            }

            $appointment = app(BookingPayments::class)->start($business, [
                'client_id' => $client->id,
                'service_id' => $service->id,
                'professional_id' => $attributes['professional_id'],
                'starts_at' => $startsAt,
                'status' => Appointment::STATUS_CONFIRMED,
                'source_channel' => Appointment::SOURCE_PUBLIC_BOOKING,
                'source_reference' => $this->publicSourceReference($business, $attributes),
                'source_metadata' => [
                    'client_email' => $attributes['client_email'] ?? null,
                    'client_phone' => $attributes['client_phone'] ?? null,
                ],
                'notes' => $attributes['notes'] ?? null,
            ]);

            if ($appointment instanceof BookingPaymentOrder) {
                return redirect()->to(BookingPaymentController::link($appointment));
            }
            $this->notifier->notify($business, $appointment, false);
        } catch (ValidationException $exception) {
            $errors = $exception->errors();
            $alternatives = isset($errors['starts_at']) ? $this->booking->alternativeSlots(
                $business,
                $service,
                (int) $attributes['professional_id'],
                CarbonImmutable::parse($attributes['date'], $business->timezone),
                null,
                $attributes['starts_at'],
            )->map->format('H:i')->all() : [];
            $message = match (true) {
                isset($errors['plan']) => 'Por ahora no podemos confirmar tu reserva en línea. Contacta al negocio para coordinar tu cita.',
                ! empty($alternatives) => 'Ese horario ya no está disponible. Elige una de las opciones disponibles.',
                isset($errors['starts_at']) => 'Ese horario ya no está disponible. Busca horarios en otra fecha.',
                default => 'No pudimos confirmar tu reserva. Revisa los datos o contacta al negocio.',
            };

            return redirect()
                ->route('public-booking.show', [
                    'business' => $business->slug,
                    'service_id' => $attributes['service_id'],
                    'professional_id' => $attributes['professional_id'],
                    'date' => $attributes['date'],
                ])
                ->withInput()
                ->withErrors([isset($errors['starts_at']) ? 'starts_at' : 'booking' => $message])
                ->with('booking_alternatives', $alternatives);
        }

        return $this->redirectToConfirmation($business, $appointment);
    }

    public function requestConfirmation(Business $business, BookingRequest $bookingRequest): Response
    {
        abort_unless($this->publicBookingEnabled($business), 404);
        abort_unless($bookingRequest->business_id === $business->id, 404);

        $bookingRequest->load(['client', 'professional', 'service']);

        return response()->view('public-booking.confirmation', [
            'business' => $business,
            'appointment' => null,
            'bookingRequest' => $bookingRequest,
        ], 200, ['Cache-Control' => 'private, no-store', 'Referrer-Policy' => 'no-referrer']);
    }

    public function confirmation(Business $business, int $appointment): Response
    {
        abort_unless($this->publicBookingEnabled($business), 404);

        $appointment = $business->appointments()
            ->with(['client', 'professional', 'service'])
            ->whereKey($appointment)
            ->firstOrFail();

        return response()->view('public-booking.confirmation', [
            'business' => $business,
            'appointment' => $appointment,
            'bookingRequest' => null,
        ], 200, ['Cache-Control' => 'private, no-store', 'Referrer-Policy' => 'no-referrer']);
    }

    public function confirmProposal(Business $business, BookingRequest $bookingRequest, AppointmentNotificationService $notifications): View|RedirectResponse
    {
        $this->authorizePublicProposal($business, $bookingRequest);
        try {
            $appointment = DB::transaction(function () use ($business, $bookingRequest): Appointment|BookingPaymentOrder|null {
                $business->newQuery()->whereKey($business->id)->lockForUpdate()->firstOrFail();
                $bookingRequest = $this->lockPendingProposal($business, $bookingRequest);
                if (! $bookingRequest) {
                    return null;
                }

                $metadata = $bookingRequest->source_metadata;
                $proposal = $metadata['alternative_proposal'];
                $startsAt = BookingTime::fromInstant($proposal['proposed_starts_at'], $business->timezone);
                $metadata['alternative_proposal']['status'] = 'client_confirmed';
                $metadata['alternative_proposal']['client_responded_at'] = now()->toISOString();

                $bookingRequest->update([
                    'professional_id' => (int) $proposal['professional_id'],
                    'starts_at' => $startsAt,
                    'ends_at' => BookingTime::finish($startsAt, $bookingRequest->service->duration_minutes),
                    'source_metadata' => $metadata,
                    'decision_notes' => trim((string) ($bookingRequest->decision_notes."\nCliente confirmo horario alternativo.")),
                ]);

                $appointment = $this->booking->approveBookingRequest($bookingRequest->refresh(), null, 'Cliente confirmo horario alternativo.');
                BookingNotification::recordProposalResponse($business, $bookingRequest, BookingNotification::ACCEPTED);

                return $appointment;
            });
        } catch (ValidationException $exception) {
            $conflict = isset($exception->errors()['starts_at']);
            return view('public-booking.proposal-response', [
                'business' => $business,
                'title' => $conflict ? 'Ese horario ya no está disponible' : 'No pudimos confirmar la cita',
                'message' => $conflict ? 'Crea una nueva reserva para ver horarios disponibles.' : 'Contacta al negocio para coordinar tu cita.',
                'tone' => 'warning',
            ]);
        }

        if (! $appointment) {
            return $this->proposalAlreadyHandled($business);
        }

        if ($appointment instanceof BookingPaymentOrder) {
            return redirect()->to(BookingPaymentController::link($appointment));
        }

        $notifications->bookingAlternativeAcceptedByClient($appointment);

        return $this->redirectToConfirmation($business, $appointment);
    }

    private function redirectToConfirmation(Business $business, Appointment $appointment): RedirectResponse
    {
        $optional = app(\App\Services\BookingPaymentPolicy::class)->simulatorAvailable()
            ? $business->bookingPaymentOrders()->where('appointment_id', $appointment->id)
                ->where('status', 'pending')->where('expires_at', '>', now('UTC'))->first()
            : null;
        if ($optional) {
            return redirect()->to(BookingPaymentController::link($optional));
        }

        return redirect()->to(URL::temporarySignedRoute('public-booking.confirmation', now()->addHour(), [
            'business' => $business->slug,
            'appointment' => $appointment->id,
        ]));
    }

    public function rejectProposal(Business $business, BookingRequest $bookingRequest, AppointmentNotificationService $notifications): View
    {
        $this->authorizePublicProposal($business, $bookingRequest);

        $rejectedRequest = DB::transaction(function () use ($business, $bookingRequest): ?BookingRequest {
            $bookingRequest = $this->lockPendingProposal($business, $bookingRequest);
            if (! $bookingRequest) {
                return null;
            }

            $metadata = $bookingRequest->source_metadata;
            $metadata['alternative_proposal']['status'] = 'client_rejected';
            $metadata['alternative_proposal']['client_responded_at'] = now()->toISOString();

            $bookingRequest->update([
                'status' => BookingRequest::STATUS_REJECTED,
                'decided_at' => now(),
                'decided_by' => null,
                'decision_notes' => trim((string) ($bookingRequest->decision_notes."\nCliente rechazo horario alternativo.")),
                'source_metadata' => $metadata,
            ]);
            BookingNotification::recordProposalResponse($business, $bookingRequest, BookingNotification::REJECTED);

            return $bookingRequest;
        });

        if (! $rejectedRequest) {
            return $this->proposalAlreadyHandled($business);
        }

        $notifications->bookingAlternativeRejectedByClient($rejectedRequest);

        return view('public-booking.proposal-response', [
            'business' => $business,
            'title' => 'Respuesta recibida',
            'message' => 'Registramos que no puedes asistir en el horario propuesto. Puedes crear otra reserva cuando quieras.',
            'tone' => 'neutral',
        ]);
    }

    private function lockPendingProposal(Business $business, BookingRequest $bookingRequest): ?BookingRequest
    {
        $lockedRequest = $business->bookingRequests()->whereKey($bookingRequest->id)->lockForUpdate()->firstOrFail();
        $proposal = $lockedRequest->source_metadata['alternative_proposal'] ?? [];

        return $lockedRequest->status === BookingRequest::STATUS_PENDING
            && ($proposal['status'] ?? null) === 'proposed'
            && ($proposal['version'] ?? null) === request()->query('version')
            && now()->lt(BookingProposalExpiry::deadline($proposal))
            ? $lockedRequest
            : null;
    }

    private function proposalAlreadyHandled(Business $business): View
    {
        return view('public-booking.proposal-response', [
            'business' => $business,
            'title' => 'Esta propuesta ya fue gestionada',
            'message' => 'Esta propuesta ya no admite respuestas.',
            'tone' => 'neutral',
        ]);
    }

    private function publicBookingEnabled(Business $business): bool
    {
        $settings = $business->settings()->firstOrCreate([]);
        $subscription = app(SubscriptionManager::class)->ensure($business);

        return $subscription->hasOperationalAccess()
            && (bool) ($settings->public_booking_settings['allow_public_booking'] ?? false);
    }

    private function authorizePublicProposal(Business $business, BookingRequest $bookingRequest): void
    {
        abort_unless($bookingRequest->business_id === $business->id, 404);
        abort_unless(app(SubscriptionManager::class)->ensure($business)->hasOperationalAccess(), 404);
    }

    private function publicSourceReference(Business $business, array $attributes): string
    {
        return 'public:'.hash('sha256', implode('|', [
            $business->id,
            $attributes['service_id'],
            $attributes['professional_id'],
            $attributes['date'],
            $attributes['starts_at'],
            strtolower((string) ($attributes['client_email'] ?? '')),
            preg_replace('/\D+/', '', (string) ($attributes['client_phone'] ?? '')),
            mb_strtolower(trim((string) $attributes['client_name'])),
        ]));
    }
}
