<?php

namespace App\Http\Controllers;

use App\Models\Appointment;
use App\Support\BookingTime;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\View\View;

class ReportController extends Controller
{
    public function __invoke(Request $request): View
    {
        $business = app('activeBusiness');
        $today = BookingTime::now($business->timezone);
        $startDate = BookingTime::filterDate($request->query('start_date'), $today->startOfMonth())->startOfDay();
        $endDate = BookingTime::filterDate($request->query('end_date'), $today->endOfMonth())->endOfDay();
        if (($request->query('start_date') !== null && $request->query('start_date') !== $startDate->toDateString())
            || ($request->query('end_date') !== null && $request->query('end_date') !== $endDate->toDateString())) {
            session()->now('date_filter_warning', 'Una fecha del reporte no es válida. Revisa el rango seleccionado.');
        }

        if ($endDate->lessThan($startDate)) {
            [$startDate, $endDate] = [$endDate->startOfDay(), $startDate->endOfDay()];
        }

        $appointments = $business->appointments()
            ->with(['client', 'professional', 'service'])
            ->whereBetween('starts_at', [$startDate, $endDate])
            ->orderBy('starts_at')
            ->get();

        $completedAppointments = $appointments->where('status', 'completed');
        $estimatedRevenueCents = $completedAppointments->sum(fn (Appointment $appointment): int => $this->estimate($appointment));

        return view('reports.index', [
            'business' => $business,
            'startDate' => $startDate,
            'endDate' => $endDate,
            'metrics' => [
                'appointments' => $appointments->count(),
                'completed' => $completedAppointments->count(),
                'cancelled' => $appointments->where('status', 'cancelled')->count(),
                'estimatedRevenueCents' => $estimatedRevenueCents,
                'averageTicketCents' => $completedAppointments->count() > 0 ? (int) round($estimatedRevenueCents / $completedAppointments->count()) : 0,
                'newClients' => $business->clients()->whereBetween('created_at', [$startDate->utc(), $endDate->utc()])->count(),
            ],
            'appointmentsByStatus' => $this->appointmentsByStatus($appointments),
            'topServices' => $this->topServices($appointments),
            'topProfessionals' => $this->topProfessionals($appointments),
            'recentClients' => $business->clients()->latest()->take(6)->get(),
            'upcomingAppointments' => $business->appointments()
                ->with(['client', 'professional', 'service'])
                ->where('starts_at', '>=', now($business->timezone))
                ->orderBy('starts_at')
                ->take(6)
                ->get(),
        ]);
    }

    private function appointmentsByStatus(Collection $appointments): array
    {
        $labels = [
            'scheduled' => 'Programadas',
            'confirmed' => 'Confirmadas',
            'cancelled' => 'Canceladas',
            'completed' => 'Completadas',
        ];

        return collect($labels)
            ->map(fn (string $label, string $status): array => [
                'label' => $label,
                'count' => $appointments->where('status', $status)->count(),
            ])
            ->values()
            ->all();
    }

    private function topServices(Collection $appointments): Collection
    {
        return $appointments
            ->filter(fn (Appointment $appointment): bool => $appointment->service !== null)
            ->groupBy('service_id')
            ->map(fn (Collection $items): array => [
                'name' => $items->first()->service->name,
                'count' => $items->count(),
                'revenue_cents' => $items->where('status', 'completed')->sum(fn (Appointment $appointment): int => $this->estimate($appointment)),
            ])
            ->sortByDesc('count')
            ->take(5)
            ->values();
    }

    private function topProfessionals(Collection $appointments): Collection
    {
        return $appointments
            ->filter(fn (Appointment $appointment): bool => $appointment->professional !== null)
            ->groupBy('professional_id')
            ->map(fn (Collection $items): array => [
                'name' => $items->first()->professional->name,
                'count' => $items->count(),
                'completed' => $items->where('status', 'completed')->count(),
            ])
            ->sortByDesc('count')
            ->take(5)
            ->values();
    }

    private function estimate(Appointment $appointment): int
    {
        return $appointment->agreed_price_minor ?? $appointment->service?->price_cents ?? 0;
    }
}
