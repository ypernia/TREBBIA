<?php

namespace App\Services;

use App\Models\BookingPaymentSetting;
use App\Models\Business;
use App\Models\Service;
use Illuminate\Validation\ValidationException;

class BookingPaymentPolicy
{
    public const MODES = [
        'in_person' => 'Presencial',
        'optional' => 'Pago online opcional',
        'full' => 'Pago anticipado del 100 %',
        'fixed' => 'Anticipo fijo',
        'percent' => 'Anticipo porcentual',
    ];

    public const GRANTS = [
        'disabled' => 'Deshabilitado',
        'plan' => 'Incluido en el plan',
        'addon' => 'Complemento mensual',
        'trial' => 'Prueba autorizada',
        'courtesy' => 'Cortesía',
    ];

    public function allowed(Business $business, BookingPaymentSetting $setting): bool
    {
        if ($setting->grant_mode === 'disabled' || $setting->grant_expires_at?->lte(now())
            || $business->currency !== 'COP') {
            return false;
        }

        $subscription = app(SubscriptionManager::class)->ensure($business);

        return $subscription->hasOperationalAccess()
            && ($setting->grant_mode !== 'plan' || ($subscription->status === 'active' && $subscription->plan?->includes_booking_payments));
    }

    public function setting(Business $business): ?BookingPaymentSetting
    {
        $setting = $business->bookingPaymentSetting()->first();
        if ($setting) {
            return $setting;
        }
        $subscription = $business->subscription()->with('plan')->first();

        return $subscription?->status === 'active' && $subscription->plan?->includes_booking_payments
            ? new BookingPaymentSetting(['grant_mode' => 'plan', 'mode' => 'in_person', 'payment_minutes' => 15, 'enabled' => false])
            : null;
    }

    public function simulatorAvailable(): bool
    {
        return app()->environment('local', 'testing') && config('booking-payments.simulator');
    }

    public function resolve(Business $business, Service $service): ?array
    {
        $setting = $business->bookingPaymentSetting()->first();
        if (! $setting?->enabled || $setting->provider !== 'simulated' || ! $this->simulatorAvailable()
            || ! $this->allowed($business, $setting) || $service->price_type !== Service::PRICE_FIXED
            || (int) $service->price_cents <= 0) {
            return null;
        }

        $rule = $business->bookingServicePaymentRules()->where('service_id', $service->id)->first() ?? $setting;
        $total = (int) $service->price_cents;
        $due = match ($rule->mode) {
            'in_person' => 0,
            'fixed' => (int) $rule->deposit,
            'percent' => intdiv($total * (int) $rule->deposit + 5000, 10000),
            default => $total,
        };
        if ($rule->mode !== 'in_person' && ($due <= 0 || $due > $total)) {
            throw ValidationException::withMessages(['payment' => 'El anticipo supera el precio del servicio o no es válido. Contacta al negocio.']);
        }

        return [
            'mode' => $rule->mode, 'deposit' => $rule->deposit, 'total_minor' => $total, 'due_minor' => $due,
            'currency' => 'COP', 'provider' => $setting->provider, 'minutes' => $setting->payment_minutes,
        ];
    }
}
