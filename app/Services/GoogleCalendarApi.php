<?php

namespace App\Services;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;

class GoogleCalendarApi
{
    public const SCOPE = 'https://www.googleapis.com/auth/calendar.app.created';

    public function configured(): bool
    {
        return filled(config('services.google_calendar.client_id')) && filled(config('services.google_calendar.client_secret'));
    }

    public function token(array $attributes): array
    {
        return Http::asForm()->connectTimeout(3)->timeout(8)->post('https://oauth2.googleapis.com/token', $attributes + [
            'client_id' => config('services.google_calendar.client_id'),
            'client_secret' => config('services.google_calendar.client_secret'),
        ])->throw()->json();
    }

    public function calendar(string $accessToken): PendingRequest
    {
        return Http::withToken($accessToken)->connectTimeout(3)->timeout(8)
            ->baseUrl('https://www.googleapis.com/calendar/v3');
    }
}
