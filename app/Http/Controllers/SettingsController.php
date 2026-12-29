<?php

namespace App\Http\Controllers;

use App\Models\Branch;
use App\Models\WhatsAppAccount;
use App\Services\PlanEntitlements;
use App\Support\BusinessIndustries;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class SettingsController extends Controller
{
    public function index(): View
    {
        $business = app('activeBusiness');
        $settings = $business->settings()->firstOrCreate([]);

        return view('settings.index', [
            'business' => $business,
            'settings' => $settings,
            'whatsappAccount' => $business->whatsappAccounts()->latest()->first(),
            'whatsappSetup' => $this->whatsappSetup($business, $settings),
            'branches' => $business->branches()->latest()->get(),
            'users' => $business->businessUsers()->with('user')->latest()->get(),
            'invitations' => $business->invitations()->where('status', 'pending')->latest()->get(),
            'professionals' => $business->professionals()->orderBy('name')->get(),
            'roles' => config('trebbia.roles'),
            'userLimit' => app(PlanEntitlements::class)->limit($business, 'users'),
            'timezones' => $this->timezones(),
            'currencies' => $this->currencies(),
            'slotIntervals' => [10, 15, 20, 30, 45, 60],
            'bookingNoticeOptions' => [
                0 => 'Sin aviso minimo',
                60 => '1 hora',
                120 => '2 horas',
                240 => '4 horas',
                1440 => '1 dia',
                2880 => '2 dias',
            ],
            'whatsappDefaults' => $this->defaultWhatsappSettings($business),
            'appointmentStatusOptions' => [
                'scheduled' => 'Programada',
                'confirmed' => 'Confirmada',
            ],
        ]);
    }

    public function updateBusiness(Request $request): RedirectResponse
    {
        $attributes = $request->validate([
            'name' => ['required', 'string', 'max:160'],
            ...BusinessIndustries::validationRules(),
            'email' => ['nullable', 'email', 'max:180'],
            'phone' => ['required_if:enabled,1', 'nullable', 'string', 'max:60'],
            'timezone' => ['required', Rule::in(array_keys($this->timezones()))],
            'currency' => ['required', Rule::in(array_keys($this->currencies()))],
        ]);
        unset($attributes['industry_other']);
        $attributes['industry'] = BusinessIndustries::resolveFromRequest($request);

        if ($request->boolean('allow_public_booking')) {
            abort_unless(app(PlanEntitlements::class)->can(app('activeBusiness'), 'public_booking.enabled'), 403);
        }

        \Illuminate\Support\Facades\DB::transaction(function () use ($attributes): void {
            $business = app('activeBusiness')->newQuery()->lockForUpdate()->findOrFail(app('activeBusiness')->id);
            if (($business->timezone !== $attributes['timezone'] || $business->currency !== $attributes['currency'])
                && $business->bookingPaymentHolds()->where('status', 'active')->where('expires_at', '>', now('UTC'))->exists()) {
                throw \Illuminate\Validation\ValidationException::withMessages(['timezone' => 'Espera a que terminen los pagos pendientes antes de cambiar la zona horaria o la moneda.']);
            }
            $business->update($attributes);
        });

        return redirect()->route('settings.index')->with('status', 'Perfil del negocio actualizado.');
    }

    public function updatePreferences(Request $request): RedirectResponse
    {
        $attributes = $request->validate([
            'slot_interval_minutes' => ['required', 'integer', Rule::in([10, 15, 20, 30, 45, 60])],
            'booking_notice_minutes' => ['required', 'integer', Rule::in([0, 60, 120, 240, 1440, 2880])],
            'allow_public_booking' => ['nullable', 'boolean'],
            'require_manual_confirmation' => ['nullable', 'boolean'],
            'notify_email' => ['nullable', 'boolean'],
            'notify_whatsapp' => ['nullable', 'boolean'],
        ]);

        app('activeBusiness')->settings()->firstOrCreate([])->update([
            'slot_interval_minutes' => $attributes['slot_interval_minutes'],
            'booking_notice_minutes' => $attributes['booking_notice_minutes'],
            'public_booking_settings' => [
                'allow_public_booking' => $request->boolean('allow_public_booking'),
                'require_manual_confirmation' => $request->boolean('require_manual_confirmation'),
            ],
            'notification_preferences' => [
                'email' => $request->boolean('notify_email'),
                'whatsapp' => $request->boolean('notify_whatsapp'),
            ],
        ]);

        return redirect()->route('settings.index')->with('status', 'Preferencias actualizadas.');
    }

    public function updateWhatsapp(Request $request): RedirectResponse
    {
        $business = app('activeBusiness');
        if ($request->boolean('enabled')) {
            abort_unless(app(PlanEntitlements::class)->can($business, 'whatsapp_link.enabled'), 403);
        }

        $attributes = $request->validate([
            'enabled' => ['nullable', 'boolean'],
            'phone' => ['nullable', 'string', 'max:60'],
            'display_name' => ['nullable', 'string', 'max:140'],
            'entry_message' => ['required', 'string', 'max:240'],
            'welcome_message' => ['required', 'string', 'max:500'],
            'unavailable_message' => ['required', 'string', 'max:500'],
            'confirmation_message' => ['required', 'string', 'max:500'],
            'appointment_status' => ['required', Rule::in(['scheduled', 'confirmed'])],
            'phone_number_id' => ['nullable', 'string', 'max:120'],
            'waba_id' => ['nullable', 'string', 'max:120'],
            'access_token' => ['nullable', 'string', 'max:4000'],
            'billing_owner_confirmed' => ['nullable', 'boolean'],
        ]);

        if (filled($attributes['phone_number_id'] ?? null)) {
            abort_unless(app(PlanEntitlements::class)->can($business, 'whatsapp_auto.enabled'), 403);
        }

        abort_if(
            ($attributes['phone_number_id'] ?? null) && ! $request->boolean('billing_owner_confirmed'),
            422,
            'Confirma que la WABA, el numero y la facturacion pertenecen al negocio.',
        );

        $cloudApiConfigured = filled($attributes['phone_number_id'] ?? null);
        $settings = array_merge($this->defaultWhatsappSettings($business), [
            'enabled' => $request->boolean('enabled'),
            'phone' => $this->normalizeWhatsappPhone($attributes['phone'] ?? ''),
            'display_name' => $attributes['display_name'] ?: $business->name,
            'entry_message' => $attributes['entry_message'],
            'welcome_message' => $attributes['welcome_message'],
            'unavailable_message' => $attributes['unavailable_message'],
            'confirmation_message' => $attributes['confirmation_message'],
            'appointment_status' => $attributes['appointment_status'],
            'mode' => $cloudApiConfigured ? 'cloud_api_manual' : 'link',
            'status' => $request->boolean('enabled') ? ($cloudApiConfigured ? 'configured' : 'link_ready') : 'disabled',
            'billing_model' => $cloudApiConfigured ? 'business_owned' : null,
            'billing_owner_confirmed' => $cloudApiConfigured && $request->boolean('billing_owner_confirmed'),
        ]);

        $business->settings()->firstOrCreate([])->update(['whatsapp_settings' => $settings]);

        if ($attributes['phone_number_id'] ?? null) {
            abort_if(
                WhatsAppAccount::where('phone_number_id', $attributes['phone_number_id'])
                    ->where('business_id', '!=', $business->id)
                    ->exists(),
                422,
                'Este phone number ID ya esta asociado a otro negocio.',
            );

            $account = WhatsAppAccount::updateOrCreate(
                ['phone_number_id' => $attributes['phone_number_id']],
                [
                    'business_id' => $business->id,
                    'display_name' => $settings['display_name'],
                    'phone' => $settings['phone'],
                    'waba_id' => $attributes['waba_id'] ?? null,
                    'is_active' => $settings['enabled'],
                    'status' => $settings['enabled'] ? 'configured' : 'disabled',
                    'metadata' => [
                        'mode' => 'cloud_api_manual',
                        'billing_model' => 'business_owned',
                        'billing_owner_confirmed' => true,
                    ],
                ],
            );

            if ($attributes['access_token'] ?? null) {
                $account->update(['access_token' => $attributes['access_token']]);
            }
        }

        return redirect()->route('settings.index')->with('status', 'Canal WhatsApp actualizado.');
    }

    public function storeBranch(Request $request): RedirectResponse
    {
        $business = app('activeBusiness');
        abort_unless(app(PlanEntitlements::class)->can($business, 'branch.manage'), 403);

        if (! app(PlanEntitlements::class)->hasCapacity($business, 'branches')) {
            return back()->withErrors(['name' => 'Alcanzaste el limite de sedes de tu membresia.'])->withInput();
        }

        $branch = $business->branches()->create($this->validatedBranch($request));
        $this->syncMainBranch($branch, $request->boolean('is_main'));

        return redirect()->route('settings.index')->with('status', 'Sede creada.');
    }

    public function updateBranch(Request $request, Branch $branch): RedirectResponse
    {
        $this->authorizeBranch($branch);
        abort_unless(app(PlanEntitlements::class)->can(app('activeBusiness'), 'branch.manage'), 403);

        $branch->update($this->validatedBranch($request));
        $this->syncMainBranch($branch, $request->boolean('is_main'));

        return redirect()->route('settings.index')->with('status', 'Sede actualizada.');
    }

    public function destroyBranch(Branch $branch): RedirectResponse
    {
        $this->authorizeBranch($branch);
        abort_unless(app(PlanEntitlements::class)->can(app('activeBusiness'), 'branch.manage'), 403);

        if ($branch->is_main) {
            return back()->withErrors(['branch' => 'No puedes archivar la sede principal. Primero marca otra sede como principal.']);
        }

        if ($branch->is_active && app('activeBusiness')->branches()->where('is_active', true)->count() <= 1) {
            return back()->withErrors(['branch' => 'No puedes archivar la unica sede activa del negocio.']);
        }

        app('activeBusiness')->professionals()->where('branch_id', $branch->id)->update(['branch_id' => null]);
        app('activeBusiness')->resources()->where('branch_id', $branch->id)->update(['branch_id' => null]);
        $branch->delete();

        return redirect()->route('settings.index')->with('status', 'Sede archivada.');
    }

    private function validatedBranch(Request $request): array
    {
        return $request->validate([
            'name' => ['required', 'string', 'max:140'],
            'phone' => ['nullable', 'string', 'max:60'],
            'address' => ['nullable', 'string', 'max:240'],
            'is_main' => ['nullable', 'boolean'],
            'is_active' => ['nullable', 'boolean'],
        ]) + [
            'is_main' => $request->boolean('is_main'),
            'is_active' => $request->boolean('is_active'),
        ];
    }

    private function syncMainBranch(Branch $branch, bool $isMain): void
    {
        if (! $isMain) {
            return;
        }

        app('activeBusiness')->branches()
            ->whereKeyNot($branch->id)
            ->update(['is_main' => false]);
    }

    private function authorizeBranch(Branch $branch): void
    {
        abort_unless($branch->business_id === app('activeBusiness')->id, 404);
    }

    private function timezones(): array
    {
        return [
            'America/Bogota' => 'Bogota',
            'America/Lima' => 'Lima',
            'America/Mexico_City' => 'Ciudad de Mexico',
            'America/New_York' => 'Nueva York',
            'America/Santiago' => 'Santiago',
            'Europe/Madrid' => 'Madrid',
        ];
    }

    private function currencies(): array
    {
        return [
            'COP' => 'COP',
            'USD' => 'USD',
            'MXN' => 'MXN',
            'PEN' => 'PEN',
            'CLP' => 'CLP',
            'EUR' => 'EUR',
        ];
    }

    private function defaultWhatsappSettings($business): array
    {
        return [
            'enabled' => false,
            'phone' => $this->normalizeWhatsappPhone($business->phone ?? ''),
            'display_name' => $business->name,
            'entry_message' => 'Hola, quiero agendar una cita',
            'welcome_message' => 'Hola, soy el asistente de reservas de '.$business->name.'. Te ayudo a encontrar un horario disponible.',
            'unavailable_message' => 'No encontre horarios disponibles para esa opcion. Probemos con otra fecha u horario.',
            'confirmation_message' => 'Listo, tu cita quedo registrada. Te esperamos.',
            'appointment_status' => 'scheduled',
            'mode' => 'link',
            'status' => 'not_configured',
            'billing_model' => null,
            'billing_owner_confirmed' => false,
        ];
    }

    private function whatsappSetup($business, $settings): array
    {
        $whatsapp = array_merge($this->defaultWhatsappSettings($business), $settings->whatsapp_settings ?? []);
        $account = $business->whatsappAccounts()->latest()->first();
        $phone = preg_replace('/\D+/', '', $whatsapp['phone'] ?? '');
        $linkReady = (bool) ($whatsapp['enabled'] ?? false) && filled($phone);
        $publicBooking = $settings->public_booking_settings ?? [];
        $hasToken = filled($account?->access_token);
        $hasCloudApi = filled($account?->phone_number_id) && filled($account?->waba_id) && $hasToken;
        $webhookConfigured = filled(config('services.whatsapp.verify_token')) && filled(config('services.whatsapp.app_secret'));
        $billingConfirmed = (bool) ($whatsapp['billing_owner_confirmed'] ?? false);
        $connected = $hasCloudApi && $webhookConfigured && $billingConfirmed && $account?->status === 'connected';

        $steps = [
            [
                'title' => 'Reservas publicas',
                'description' => 'Activa la pagina publica para que el cliente pueda elegir servicio, profesional y horario.',
                'complete' => (bool) ($publicBooking['allow_public_booking'] ?? false),
                'action' => route('settings.index').'#agenda-preferences',
                'action_label' => 'Activar reservas',
            ],
            [
                'title' => 'Numero WhatsApp',
                'description' => 'Guarda el numero real del negocio para generar el enlace y el QR de reservas.',
                'complete' => filled($phone),
                'action' => '#whatsapp-channel',
                'action_label' => 'Configurar numero',
            ],
            [
                'title' => 'Modo enlace listo',
                'description' => 'El cliente abre WhatsApp con un mensaje preparado y el negocio conserva el control de agenda en TREBBIA.',
                'complete' => $linkReady,
                'action' => $linkReady ? 'https://wa.me/'.$phone.'?text='.rawurlencode($whatsapp['entry_message'] ?? 'Hola, quiero agendar una cita') : '#whatsapp-channel',
                'action_label' => $linkReady ? 'Probar enlace' : 'Completar canal',
            ],
            [
                'title' => 'Demo comercial',
                'description' => 'Usa el simulador para mostrar como TREBBIA convierte una conversacion en una cita.',
                'complete' => true,
                'action' => route('whatsapp-simulator.index'),
                'action_label' => 'Abrir simulador',
            ],
            [
                'title' => 'Automatizacion asistida',
                'description' => 'Cuando el negocio quiera respuestas automaticas reales, TREBBIA acompana la activacion de Meta Cloud API.',
                'complete' => $connected,
                'action' => '#assisted-activation',
                'action_label' => 'Ver estado',
            ],
        ];

        $completed = collect($steps)->where('complete', true)->count();

        return [
            'status' => $connected ? 'Automatico conectado' : ($linkReady ? 'Modo enlace activo' : 'Pendiente'),
            'completed' => $completed,
            'total' => count($steps),
            'percent' => (int) round(($completed / count($steps)) * 100),
            'link_ready' => $linkReady,
            'has_cloud_api' => $hasCloudApi,
            'webhook_configured' => $webhookConfigured,
            'billing_confirmed' => $billingConfirmed,
            'last_webhook_at' => $account?->last_webhook_at,
            'steps' => $steps,
        ];
    }

    private function normalizeWhatsappPhone(string $value): string
    {
        return preg_replace('/\D+/', '', $value) ?: '';
    }
}
