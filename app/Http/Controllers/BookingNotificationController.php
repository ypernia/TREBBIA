<?php

namespace App\Http\Controllers;

use App\Models\BookingNotification;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class BookingNotificationController extends Controller
{
    public function index(Request $request): View
    {
        $business = app('activeBusiness');
        $filters = $request->validate([
            'type' => ['nullable', Rule::in(array_keys(BookingNotification::LABELS))],
            'date' => ['nullable', 'date_format:Y-m-d'],
        ]);
        $inbox = BookingNotification::inbox($business, $request->user())
            ->with(['bookingRequest.client', 'bookingRequest.service', 'appointment.client', 'appointment.service']);
        $hasUnread = (clone $inbox)->whereNull('read_at')->exists();

        if ($filters['type'] ?? null) {
            $inbox->where('type', $filters['type']);
        }

        if ($filters['date'] ?? null) {
            $day = CarbonImmutable::parse($filters['date'], $business->timezone)->startOfDay();
            $inbox->where('created_at', '>=', $day->utc())->where('created_at', '<', $day->addDay()->utc());
        }

        return view('booking-notifications.index', [
            'business' => $business,
            'notifications' => $inbox->latest('id')->paginate(20)->withQueryString(),
            'filters' => $filters,
            'hasUnread' => $hasUnread,
        ]);
    }

    public function show(Request $request, int $notification): View
    {
        $business = app('activeBusiness');
        $notice = BookingNotification::inbox($business, $request->user())
            ->with(['bookingRequest.client', 'bookingRequest.service', 'bookingRequest.appointment', 'appointment.client', 'appointment.service'])
            ->findOrFail($notification);

        return view('booking-notifications.show', compact('business', 'notice'));
    }

    public function read(Request $request, int $notification): RedirectResponse
    {
        $notice = BookingNotification::inbox(app('activeBusiness'), $request->user())->findOrFail($notification);
        BookingNotification::query()->whereKey($notice->id)->whereNull('read_at')->update(['read_at' => now()]);

        return back();
    }

    public function readAll(Request $request): RedirectResponse
    {
        BookingNotification::inbox(app('activeBusiness'), $request->user())
            ->whereNull('read_at')->update(['read_at' => now()]);

        return back();
    }
}
