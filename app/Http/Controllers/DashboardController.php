<?php

namespace App\Http\Controllers;

use App\Models\Appointment;
use App\Models\BookingRequest;
use App\Services\AlternativeSlotFinder;
use App\Services\BookingShareCenter;
use App\Support\IndustryPresets;
use Illuminate\Database\Eloquent\Builder;

class DashboardController extends Controller
{
    public function __invoke(BookingShareCenter $shareCenter, AlternativeSlotFinder $alternativeSlots)
    {
        $business = app('activeBusiness');
        $today = today($business->timezone);
        $pendingRequestsQuery = $business->bookingRequests()->where('status', BookingRequest::STATUS_PENDING);
        $todayAppointmentsQuery = $business->appointments()->whereDate('starts_at', $today);
        $todayBlockedTimesQuery = $business->blockedTimes()->whereDate('starts_at', $today);
        $contactFollowUpQuery = $business->appointments()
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
            });
        $todayPendingAppointments = (clone $todayAppointmentsQuery)->where('status', Appointment::STATUS_SCHEDULED)->count();
        $attentionCount = (clone $pendingRequestsQuery)->count() + $todayPendingAppointments + (clone $contactFollowUpQuery)->count();
        $pendingBookingRequests = $business->bookingRequests()
            ->with(['client', 'professional', 'service', 'resource'])
            ->where('status', BookingRequest::STATUS_PENDING)
            ->when(request('attention') === 'today', fn (Builder $query): Builder => $query->whereDate('starts_at', $today))
            ->orderBy('starts_at')
            ->take(5)
            ->get();
        $pendingBookingRequestAlternatives = $pendingBookingRequests
            ->mapWithKeys(fn (BookingRequest $bookingRequest): array => [
                $bookingRequest->id => $alternativeSlots->forBookingRequest($bookingRequest),
            ]);

        return view('dashboard', [
            'business' => $business,
            'todayStatus' => [
                'attention_count' => $attentionCount,
                'state' => $attentionCount > 0 ? 'attention' : 'ok',
                'title' => $attentionCount > 0 ? 'Requiere tu atencion' : 'Todo en orden',
                'message' => $attentionCount > 0
                    ? 'Hay solicitudes o citas que necesitan una decision.'
                    : 'No hay pendientes criticos para hoy.',
            ],
            'metrics' => [
                'todayAppointments' => (clone $todayAppointmentsQuery)->count(),
                'todayConfirmedAppointments' => (clone $todayAppointmentsQuery)->where('status', Appointment::STATUS_CONFIRMED)->count(),
                'todayPendingAppointments' => $todayPendingAppointments,
                'upcomingAppointments' => $business->appointments()->where('starts_at', '>=', now())->count(),
                'pendingRequests' => (clone $pendingRequestsQuery)->count(),
                'contactFollowUps' => (clone $contactFollowUpQuery)->count(),
                'todayBlockedTimes' => (clone $todayBlockedTimesQuery)->count(),
                'todayProfessionals' => $business->appointments()
                    ->whereDate('starts_at', $today)
                    ->whereNotNull('professional_id')
                    ->distinct('professional_id')
                    ->count('professional_id'),
                'clients' => $business->clients()->count(),
                'professionals' => $business->professionals()->where('is_active', true)->count(),
                'services' => $business->services()->where('is_active', true)->count(),
            ],
            'share' => $shareCenter->for($business),
            'industrySuggestions' => [
                'services' => collect(IndustryPresets::servicesFor($business))
                    ->reject(fn (array $service): bool => $business->services()->where('name', $service['name'])->exists())
                    ->take(4)
                    ->values(),
                'resources' => collect(IndustryPresets::resourcesFor($business))
                    ->reject(fn (array $resource): bool => $business->resources()->where('name', $resource['name'])->exists())
                    ->take(4)
                    ->values(),
                'modules' => IndustryPresets::modulesFor($business),
            ],
            'todayAppointments' => $business->appointments()
                ->with(['client', 'professional', 'service'])
                ->whereDate('starts_at', $today)
                ->orderBy('starts_at')
                ->take(6)
                ->get(),
            'todayBlockedTimes' => $business->blockedTimes()
                ->with(['professional', 'resource'])
                ->whereDate('starts_at', $today)
                ->orderBy('starts_at')
                ->take(5)
                ->get(),
            'upcomingAppointments' => $business->appointments()
                ->with(['client', 'professional', 'service'])
                ->where('starts_at', '>=', now())
                ->whereDate('starts_at', '!=', $today)
                ->orderBy('starts_at')
                ->take(5)
                ->get(),
            'pendingBookingRequests' => $pendingBookingRequests,
            'pendingBookingRequestAlternatives' => $pendingBookingRequestAlternatives,
            'contactFollowUpAppointments' => (clone $contactFollowUpQuery)
                ->with(['client', 'professional', 'service'])
                ->orderBy('starts_at')
                ->take(5)
                ->get(),
        ]);
    }
}
