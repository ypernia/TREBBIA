<?php

namespace App\Http\Controllers;

use App\Models\GoogleCalendarConnection;
use App\Models\Professional;
use App\Services\GoogleCalendarApi;
use App\Services\GoogleCalendarSync;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class GoogleCalendarController extends Controller
{
    public function __construct(private GoogleCalendarApi $api, private GoogleCalendarSync $sync) {}

    public function show(Request $request)
    {
        $professional = $this->professional($request);
        $connection = $this->connections($professional)->first();
        $operations = $connection ? DB::table('google_calendar_events')->where('connection_id', $connection->id) : null;

        return view('google-calendar.show', [
            'business' => app('activeBusiness'), 'professional' => $professional, 'configured' => $this->api->configured(),
            'connection' => $connection, 'pending' => $operations?->whereNotNull('available_at')->count() ?? 0,
        ]);
    }

    public function connect(Request $request)
    {
        abort_unless($this->api->configured(), 404);
        $professional = $this->professional($request);
        abort_if($this->connections($professional)->where('status', 'connected')->exists(), 409);
        $state = bin2hex(random_bytes(32));
        $verifier = bin2hex(random_bytes(32));
        $request->session()->put('google_calendar_oauth', [
            'state' => $state, 'verifier' => $verifier, 'professional' => $professional->id,
            'business' => $professional->business_id, 'user' => $professional->user_id,
            'expires' => now()->addMinutes(10)->timestamp,
        ]);

        return redirect()->away('https://accounts.google.com/o/oauth2/v2/auth?'.http_build_query([
            'client_id' => config('services.google_calendar.client_id'), 'redirect_uri' => $this->redirectUri(),
            'response_type' => 'code', 'scope' => GoogleCalendarApi::SCOPE, 'access_type' => 'offline',
            'prompt' => 'consent select_account', 'state' => $state, 'code_challenge_method' => 'S256',
            'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='),
        ], '', '&', PHP_QUERY_RFC3986));
    }

    public function callback(Request $request)
    {
        abort_unless($this->api->configured(), 404);
        $professional = $this->professional($request);
        abort_if($this->connections($professional)->where('status', 'connected')->exists(), 409);
        $oauth = $request->session()->pull('google_calendar_oauth');
        $state = $request->query('state');
        abort_unless($oauth && is_string($state) && hash_equals($oauth['state'], $state)
            && $oauth['expires'] >= now()->timestamp && $oauth['professional'] === $professional->id
            && $oauth['business'] === $professional->business_id && $oauth['user'] === $professional->user_id, 403);

        if ($request->filled('error')) {
            return to_route('google-calendar.show')->withErrors(['calendar' => 'Google no autorizó la conexión.']);
        }

        $code = $request->validate(['code' => 'required|string|max:2048'])['code'];
        $connection = $this->connections($professional)->first();
        $stage = 'oauth';
        try {
            $token = $this->api->token(['grant_type' => 'authorization_code', 'code' => $code,
                'redirect_uri' => $this->redirectUri(), 'code_verifier' => $oauth['verifier']]);
            if (empty($token['refresh_token']) || empty($token['access_token'])) {
                return to_route('google-calendar.show')->withErrors(['calendar' => 'Google no concedió acceso permanente. Vuelve a conectar.']);
            }
            $stage = 'calendar';
            $google = $this->api->calendar($token['access_token']);
            $save = function () use ($professional, $connection, $token, $google): void {
                $calendarId = $connection?->calendar_id;
                if ($connection && $connection->status !== 'disconnected') {
                    $google->get('/calendars/'.rawurlencode($calendarId))->throw();
                } else {
                    $calendarId = $google->post('/calendars', [
                        'summary' => 'Citas TREBBIA',
                        'timeZone' => app('activeBusiness')->timezone,
                    ])->throw()->json('id');
                }
                $saved = GoogleCalendarConnection::updateOrCreate([
                    'business_id' => $professional->business_id, 'professional_id' => $professional->id, 'user_id' => $professional->user_id,
                ], [
                    'calendar_id' => $calendarId, 'access_token' => $token['access_token'], 'refresh_token' => $token['refresh_token'],
                    'expires_at' => now()->addSeconds((int) $token['expires_in']), 'status' => 'connected',
                ]);
                DB::table('google_calendar_events')->where('connection_id', $saved->id)->whereNotNull('available_at')->update(['available_at' => now()]);
                $this->sync->upcoming($saved);
            };
            if ($connection) {
                if (Cache::lock('google-calendar:'.$connection->id, 90)->get(static function () use ($save): bool {
                    $save();

                    return true;
                }) !== true) {
                    return to_route('google-calendar.show')->withErrors(['calendar' => 'Hay una sincronización en curso. Vuelve a conectar en un momento.']);
                }
            } else {
                $save();
            }
        } catch (ConnectionException) {
            return to_route('google-calendar.show')->withErrors(['calendar' => 'El servidor no pudo comunicarse con Google. Intenta conectar de nuevo en unos minutos.']);
        } catch (RequestException $exception) {
            $response = $exception->response;
            $status = $response->status();
            $reason = $response->json('error.errors.0.reason');
            $serviceDisabled = collect((array) $response->json('error.details'))->contains(
                fn ($detail) => is_array($detail) && ($detail['reason'] ?? null) === 'SERVICE_DISABLED'
            );
            $message = match (true) {
                $stage === 'oauth' && $response->json('error') === 'invalid_client' => 'Google rechazó las credenciales OAuth. Revisa en Hostinger que el ID y el secreto pertenezcan al mismo cliente de Google Cloud.',
                $stage === 'oauth' && $response->json('error') === 'invalid_grant' => 'Google rechazó el código de autorización. Inicia de nuevo desde Mi calendario.',
                $stage === 'calendar' && ($reason === 'accessNotConfigured' || $serviceDisabled) => 'Habilita Google Calendar API en el mismo proyecto de Google Cloud donde creaste las credenciales de TREBBIA.',
                $stage === 'calendar' && in_array($reason, ['insufficientPermissions', 'insufficientAuthenticationScopes'], true) => 'Google no concedió el permiso necesario para crear el calendario. Vuelve a conectar y autoriza el acceso solicitado.',
                $stage === 'calendar' && $connection?->status === 'reconnect' && in_array($status, [403, 404], true) => 'Google no permitió acceder al calendario existente. Reconecta con la cuenta de Google con la que lo creaste.',
                $stage === 'oauth' => "Google rechazó el intercambio del código de autorización (HTTP {$status}).",
                default => "Google Calendar no pudo preparar el calendario (HTTP {$status}).",
            };

            return to_route('google-calendar.show')->withErrors(['calendar' => $message]);
        }

        return to_route('google-calendar.show')->with('status', 'Google Calendar conectado. Las próximas citas confirmadas quedaron en cola.');
    }

    public function preferences(Request $request)
    {
        $professional = $this->professional($request);
        $data = $request->validate(['reminder_minutes' => 'present|nullable|integer|min:0|max:40320']);
        $connection = $this->connections($professional)->where('status', 'connected')->firstOrFail();
        $connection->update($data);
        $this->sync->upcoming($connection);

        return to_route('google-calendar.show')->with('status', 'Recordatorio guardado.');
    }

    public function disconnect(Request $request)
    {
        $connection = $this->connections($this->professional($request))->firstOrFail();
        $disconnected = Cache::lock('google-calendar:'.$connection->id, 90)->get(function () use ($connection): bool {
            DB::transaction(function () use ($connection): void {
                $connection->update(['status' => 'disconnected', 'access_token' => null, 'refresh_token' => null, 'expires_at' => null]);
                DB::table('google_calendar_events')->where('connection_id', $connection->id)->delete();
            });

            return true;
        });

        return to_route('google-calendar.show')->with('status', $disconnected
            ? 'Calendario desvinculado. Los eventos existentes quedan en Google.'
            : 'Hay una sincronización en curso. Intenta desvincular en un momento.');
    }

    private function professional(Request $request): Professional
    {
        $business = app('activeBusiness');

        $profiles = $business->professionals()->where('user_id', $request->user()->id)->where('is_active', true)->limit(2)->get();
        abort_unless($profiles->count() === 1, 403);

        return $profiles->first();
    }

    private function connections(Professional $professional)
    {
        return GoogleCalendarConnection::where('business_id', $professional->business_id)
            ->where('professional_id', $professional->id)->where('user_id', $professional->user_id);
    }

    private function redirectUri(): string
    {
        return config('services.google_calendar.redirect_uri') ?: route('google-calendar.callback');
    }
}
