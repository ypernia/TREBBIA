<?php

namespace App\Http\Controllers;

use App\Models\BookingPaymentOrder;

use App\Models\BookingRequest;
use App\Services\AppointmentNotificationService;
use App\Services\AlternativeSlotFinder;
use App\Services\BookingEngine;
use App\Support\BookingTime;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class BookingRequestController extends Controller
{
    public function accept(Request $request, BookingRequest $bookingRequest, BookingEngine $booking, AlternativeSlotFinder $alternatives, AppointmentNotificationService $notifications): RedirectResponse
    {
        $this->authorizeTenant($bookingRequest);

        $attributes = $request->validate([
            'decision_notes' => ['nullable', 'string', 'max:800'],
        ]);

        try {
            $appointment = $booking->approveBookingRequest(
                $bookingRequest,
                $request->user()->id,
                $attributes['decision_notes'] ?? null,
            );
        } catch (ValidationException $exception) {
            if (! isset($exception->errors()['starts_at'])) {
                throw $exception;
            }
            $availableAlternatives = $alternatives->forBookingRequest($bookingRequest->refresh());

            return back()
                ->withErrors(['booking_request' => empty($availableAlternatives)
                    ? 'Ese horario ya no está disponible. Revisa la agenda para elegir otro día.'
                    : 'El horario que solicitas ya esta tomado, pero tenemos estos espacios disponibles.'])
                ->with('booking_request_alternatives', $alternatives->labels($availableAlternatives, $bookingRequest->business->timezone))
                ->with('booking_request_id', $bookingRequest->id);
        }

        if ($appointment instanceof BookingPaymentOrder) {
            return redirect()->route('agenda.index', ['date' => $bookingRequest->starts_at->toDateString()])
                ->with('status', 'Horario aceptado. La cita espera el anticipo.');
        }
        $notifications->appointmentConfirmed($appointment);

        return redirect()
            ->route('agenda.index', ['date' => $appointment->starts_at->toDateString()])
            ->with('status', 'Solicitud aceptada y cita confirmada.');
    }

    public function reject(Request $request, BookingRequest $bookingRequest, BookingEngine $booking, AppointmentNotificationService $notifications): RedirectResponse
    {
        $this->authorizeTenant($bookingRequest);

        $attributes = $request->validate([
            'decision_notes' => ['nullable', 'string', 'max:800'],
        ]);

        $rejectedRequest = $booking->rejectBookingRequest(
            $bookingRequest,
            $request->user()->id,
            $attributes['decision_notes'] ?? null,
        );

        $notifications->bookingRejected($rejectedRequest);

        return back()->with('status', 'Solicitud rechazada.');
    }

    public function propose(Request $request, BookingRequest $bookingRequest, BookingEngine $booking, AppointmentNotificationService $notifications): RedirectResponse
    {
        $this->authorizeTenant($bookingRequest);
        $business = app('activeBusiness');

        $attributes = $request->validate([
            'date' => ['required', 'date_format:Y-m-d'],
            'starts_at' => ['required', 'date_format:H:i'],
            'professional_id' => ['required', Rule::exists('professionals', 'id')->where('business_id', $business->id)->where('is_active', true)],
        ], [
            'starts_at.date_format' => 'La hora propuesta debe ser valida, por ejemplo 10:00.',
        ], [
            'date' => 'fecha propuesta',
            'starts_at' => 'hora propuesta',
            'professional_id' => 'profesional propuesto',
        ]);

        if ($bookingRequest->status !== BookingRequest::STATUS_PENDING) {
            throw ValidationException::withMessages(['booking_request' => 'Esta solicitud ya fue gestionada.']);
        }

        \App\Support\WorkCalendarAccess::authorizeProfessional($business, (int) $attributes['professional_id']);
        $startsAt = BookingTime::local($attributes['date'], $attributes['starts_at'], $business->timezone);
        $errors = $booking->validateSlot(
            $business,
            $bookingRequest->service,
            $startsAt,
            (int) $attributes['professional_id'],
            $bookingRequest->resource_id,
        );

        if ($errors !== []) {
            throw ValidationException::withMessages([
                'booking_request' => array_merge(['Ese horario propuesto ya no esta disponible. Recalcula alternativas antes de enviarlo.'], $errors),
            ]);
        }

        $bookingRequest = DB::transaction(function () use ($business, $bookingRequest, $startsAt, $attributes, $request): BookingRequest {
            $bookingRequest = $business->bookingRequests()->lockForUpdate()->findOrFail($bookingRequest->id);
            if ($bookingRequest->status !== BookingRequest::STATUS_PENDING) {
                throw ValidationException::withMessages(['booking_request' => 'Esta solicitud ya fue gestionada.']);
            }

            $metadata = $bookingRequest->source_metadata ?? [];
            $metadata['alternative_proposal'] = [
                'original_starts_at' => $bookingRequest->localStart($business->timezone)->toISOString(),
                'proposed_starts_at' => $startsAt->toISOString(),
                'professional_id' => (int) $attributes['professional_id'],
                'proposed_by' => $request->user()->id,
                'proposed_at' => now()->toISOString(),
                'version' => (string) \Illuminate\Support\Str::uuid(),
                'status' => 'proposed',
            ];

            $bookingRequest->update([
                'source_metadata' => $metadata,
                'decision_notes' => trim((string) ($bookingRequest->decision_notes."\nPropuesta enviada: ".$startsAt->format('d/m/Y H:i'))),
            ]);

            return $bookingRequest;
        });

        $notifications->bookingAlternativeProposed($bookingRequest);

        return back()->with('status', 'Horario alternativo propuesto. La solicitud original sigue pendiente hasta que el cliente confirme.');
    }

    private function authorizeTenant(BookingRequest $bookingRequest): void
    {
        abort_unless($bookingRequest->business_id === app('activeBusiness')->id, 404);
        \App\Support\WorkCalendarAccess::authorizeProfessional(app('activeBusiness'), $bookingRequest->professional_id);
    }
}
