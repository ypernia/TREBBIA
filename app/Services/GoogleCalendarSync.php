<?php

namespace App\Services;

use App\Models\Appointment;
use App\Models\Business;
use App\Models\GoogleCalendarConnection;
use App\Models\Professional;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class GoogleCalendarSync
{
    public function __construct(private GoogleCalendarApi $api) {}

    public function record(Appointment $appointment): void
    {
        if (! $this->api->configured() || ($appointment->source_metadata['simulated'] ?? false)) {
            return;
        }

        $events = DB::table('google_calendar_events');
        $published = (clone $events)->where('appointment_id', $appointment->id);
        if ($appointment->status === Appointment::STATUS_COMPLETED) {
            $published->where('action', 'upsert')->update([
                'action' => 'keep', 'available_at' => null, 'revision' => DB::raw('revision + 1'),
            ]);

            return;
        }

        $professional = Professional::where('business_id', $appointment->business_id)->find($appointment->professional_id);
        $connection = $appointment->status === Appointment::STATUS_CONFIRMED && ! $appointment->trashed()
            && $professional?->is_active && $professional->user_id
            ? GoogleCalendarConnection::where('business_id', $appointment->business_id)
                ->where('professional_id', $professional->id)->where('user_id', $professional->user_id)
                ->whereIn('status', ['connected', 'reconnect'])->first()
            : null;

        $published->when($connection, fn ($query) => $query->where('connection_id', '!=', $connection->id))
            ->where('action', '!=', 'delete')->update([
                'action' => 'delete', 'available_at' => now(), 'attempts' => 0,
                'last_error' => null, 'revision' => DB::raw('revision + 1'),
            ]);

        if ($connection) {
            $key = ['connection_id' => $connection->id, 'appointment_id' => $appointment->id];
            $events->insertOrIgnore($key + ['event_id' => self::eventId(), 'action' => 'upsert']);
            DB::table('google_calendar_events')->where($key)->update([
                'action' => 'upsert', 'available_at' => now(), 'attempts' => 0,
                'last_error' => null, 'revision' => DB::raw('revision + 1'),
            ]);
        }
    }

    public function upcoming(GoogleCalendarConnection $connection): void
    {
        $business = Business::findOrFail($connection->business_id);
        $business->appointments()->where('professional_id', $connection->professional_id)
            ->where('status', Appointment::STATUS_CONFIRMED)
            ->where('ends_at', '>=', now($business->timezone)->format('Y-m-d H:i:s'))
            ->select('id')->chunkById(100, function ($rows): void {
                foreach ($rows as $row) {
                    DB::transaction(function () use ($row): void {
                        $appointment = Appointment::whereKey($row->id)->lockForUpdate()->first();
                        if ($appointment) {
                            $this->record($appointment);
                        }
                    }, 3);
                }
            });
    }

    public function run(): int
    {
        if (! $this->api->configured()) {
            return 0;
        }

        $rows = DB::table('google_calendar_events as events')
            ->join('google_calendar_connections as connections', 'connections.id', '=', 'events.connection_id')
            ->where('connections.status', 'connected')->where('events.available_at', '<=', now())
            ->orderBy('events.available_at')->orderBy('events.id')->limit(25)->get(['events.id', 'events.connection_id']);

        foreach ($rows as $row) {
            Cache::lock('google-calendar:'.$row->connection_id, 90)->get(fn () => $this->process($row->id));
        }

        return $rows->count();
    }

    private function process(int $id): void
    {
        $table = DB::table('google_calendar_events');
        $row = (clone $table)->where('available_at', '<=', now())->find($id);
        if (! $row) {
            return;
        }
        $connection = GoogleCalendarConnection::where('status', 'connected')->find($row->connection_id);
        if (! $connection) {
            return;
        }
        $owned = Professional::where('business_id', $connection->business_id)->whereKey($connection->professional_id)
            ->where('user_id', $connection->user_id)->where('is_active', true)->exists()
            && DB::table('business_users')->where('business_id', $connection->business_id)
                ->where('user_id', $connection->user_id)->where('is_active', true)->exists();
        if (! $owned) {
            $connection->update(['status' => 'reconnect', 'access_token' => null, 'refresh_token' => null]);

            return;
        }

        $revision = (clone $table)->where('id', $row->id)->where('revision', $row->revision);
        $appointment = Appointment::withTrashed()->where('business_id', $connection->business_id)
            ->with('business')->find($row->appointment_id);
        try {
            $api = $this->api->calendar($this->accessToken($connection));
            $collection = '/calendars/'.rawurlencode($connection->calendar_id).'/events';
            $event = $collection.'/'.$row->event_id;
            if ($row->action === 'delete') {
                $response = $api->delete($event);
                if (! in_array($response->status(), [404, 410], true)) {
                    $response->throw();
                }
                // Google can retain the deleted ID. A later reactivation uses a fresh ID.
                (clone $table)->where('id', $row->id)->where('event_id', $row->event_id)
                    ->update(['event_id' => self::eventId()]);
            } elseif ($appointment && ! $appointment->trashed() && $appointment->status === Appointment::STATUS_CONFIRMED
                && $appointment->professional_id === $connection->professional_id
                && ! ($appointment->source_metadata['simulated'] ?? false)) {
                $zone = $appointment->business->timezone;
                $payload = [
                    'summary' => 'Cita programada',
                    'visibility' => 'private',
                    'start' => ['dateTime' => $appointment->localStart($zone)->toRfc3339String(), 'timeZone' => $zone],
                    'end' => ['dateTime' => $appointment->localEnd($zone)->toRfc3339String(), 'timeZone' => $zone],
                    'reminders' => ['useDefault' => false, 'overrides' => $connection->reminder_minutes === null
                        ? [] : [['method' => 'popup', 'minutes' => $connection->reminder_minutes]]],
                ];
                $response = $api->patch($event, $payload);
                if (in_array($response->status(), [404, 410], true)) {
                    $response = $api->post($collection, ['id' => $row->event_id] + $payload);
                    if ($response->status() === 409) {
                        $response = $api->patch($event, $payload);
                    }
                }
                if (in_array($response->status(), [404, 410], true)) {
                    $connection->update(['status' => 'reconnect']);
                }
                $response->throw();
            }

            $revision->update(['available_at' => null, 'attempts' => 0, 'last_error' => null]);
        } catch (ConnectionException|RequestException $exception) {
            $response = $exception instanceof RequestException ? $exception->response : null;
            $status = $response?->status();
            if ($status === 401 || $response?->json('error') === 'invalid_grant') {
                $connection->update(['status' => 'reconnect']);
            }
            $attempt = $row->attempts + 1;
            $retryAfter = (int) ($response?->header('Retry-After') ?? 0);
            $delay = max($retryAfter, min(3600, 30 * 2 ** min($attempt, 7)));
            $revision->update([
                'available_at' => now()->addSeconds($delay), 'attempts' => $attempt,
                'last_error' => $status ? 'HTTP '.$status : 'Conexión interrumpida',
            ]);
        }
    }

    private function accessToken(GoogleCalendarConnection $connection): string
    {
        if ($connection->access_token && $connection->expires_at?->gt(now()->addMinute())) {
            return $connection->access_token;
        }
        $token = $this->api->token(['grant_type' => 'refresh_token', 'refresh_token' => $connection->refresh_token]);
        $connection->update([
            'access_token' => $token['access_token'],
            'expires_at' => now()->addSeconds((int) $token['expires_in']),
            'refresh_token' => $token['refresh_token'] ?? $connection->refresh_token,
        ]);

        return $token['access_token'];
    }

    private static function eventId(): string
    {
        return str_replace('-', '', (string) Str::uuid());
    }
}
