<?php

namespace App\Services;

use App\Models\Appointment;
use App\Models\BookingPaymentOrder;
use App\Models\BookingRequest;
use App\Models\Business;
use App\Support\BookingTime;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class BookingPayments
{
    public function __construct(private BookingPaymentPolicy $policies, private AppointmentAvailabilityService $availability) {}

    public function start(Business $business, array $attributes, ?BookingRequest $request = null): Appointment|BookingPaymentOrder
    {
        if (! $this->policies->simulatorAvailable() && ! app(MercadoPagoSandbox::class)->available()) {
            return app(BookingEngine::class)->createAppointment($business, $attributes);
        }

        return DB::transaction(function () use ($business, $attributes, $request) {
            $business = Business::query()->lockForUpdate()->findOrFail($business->id);
            $service = $business->services()->where('is_active', true)->findOrFail($attributes['service_id']);
            $engine = app(BookingEngine::class);
            $reference = $attributes['source_reference'] ?? null;
            $key = $reference ? hash('sha256', ($attributes['source_channel'] ?? 'internal').'|'.$reference) : null;
            if ($key && ($existing = $business->bookingPaymentOrders()->where('request_key', $key)->first())) {
                return $existing->appointment ?? $existing;
            }
            $policy = $this->policies->resolve($business, $service);
            if (! $policy) {
                return $engine->createAppointment($business, $attributes);
            }

            $appointment = in_array($policy['mode'], ['optional', 'in_person'], true)
                ? $engine->createAppointment($business, $attributes) : null;
            if ($appointment && ($existing = $business->bookingPaymentOrders()->where('appointment_id', $appointment->id)->first())) {
                return $appointment;
            }
            if (! $appointment) {
                $entitlements = app(PlanEntitlements::class);
                if (! $entitlements->can($business, 'appointment.create') || ! $entitlements->hasCapacity($business, 'monthly_appointments')) {
                    throw ValidationException::withMessages(['plan' => 'Tu membresía no permite crear otra cita.']);
                }

                $professional = $business->professionals()->where('is_active', true)->findOrFail($attributes['professional_id']);
                $resource = isset($attributes['resource_id']) ? $business->resources()->where('is_active', true)->findOrFail($attributes['resource_id']) : null;
                foreach (['client_id' => 'clients', 'branch_id' => 'branches'] as $field => $relation) {
                    if (! empty($attributes[$field])) {
                        $business->{$relation}()->findOrFail($attributes[$field]);
                    }
                }
                $start = $attributes['starts_at'] instanceof \DateTimeInterface
                    ? BookingTime::fromInstant($attributes['starts_at'], $business->timezone)
                    : BookingTime::fromStorage($attributes['starts_at'], $business->timezone);
                $end = BookingTime::finish($start, $service->duration_minutes);
                [$from, $until] = $this->availability->occupied($service, $start, $end);
                $errors = $this->availability->validate($business, $service, $start, $end, $professional->id, $resource?->id);
                $expires = now('UTC')->addMinutes($policy['minutes'])->min($from);
                if ($errors !== [] || $expires->isPast()) {
                    throw ValidationException::withMessages(['starts_at' => $errors ?: ['No hay tiempo para completar el anticipo.']]);
                }
            }

            $order = $business->bookingPaymentOrders()->create([
                'booking_request_id' => $request?->id, 'appointment_id' => $appointment?->id,
                'reference' => (string) Str::uuid(), 'request_key' => $key,
                'provider' => $policy['provider'], 'status' => $policy['mode'] === 'in_person' ? 'in_person' : 'pending',
                'currency' => $policy['currency'], 'total_minor' => $policy['total_minor'], 'due_minor' => $policy['due_minor'],
                'policy' => $policy, 'expires_at' => isset($expires) ? $expires->utc() : ($policy['mode'] === 'optional' ? now('UTC')->addMinutes($policy['minutes']) : null),
            ]);
            if ($order->provider === 'mercado_pago_test') {
                $order->forceFill(['mercado_pago_test_account_id' => $business->mercadoPagoTestAccount()->firstOrFail()->id])->save();
            }
            if ($appointment) {
                return $appointment;
            }
            $order->hold()->create([
                'business_id' => $business->id, 'professional_id' => $professional->id, 'resource_id' => $resource?->id,
                'occupied_from' => $from->utc()->format('Y-m-d H:i:s'), 'occupied_until' => $until->utc()->format('Y-m-d H:i:s'),
                'expires_at' => $expires->utc(), 'booking' => [
                    ...$attributes, 'starts_at' => $start->toIso8601String(), 'timezone' => $business->timezone,
                    'end' => $end->toIso8601String(), 'status' => Appointment::STATUS_CONFIRMED,
                ],
            ]);

            return $order;
        }, 3);
    }

    public function simulate(BookingPaymentOrder $order, string $result): BookingPaymentOrder
    {
        abort_unless($this->policies->simulatorAvailable() && $order->provider === 'simulated' && $order->due_minor > 0, 404);
        abort_unless(in_array($result, ['processing', 'rejected', 'approved'], true), 422);

        return $this->applyResult($order, $result, 'simulated:'.$order->reference);
    }

    public function applyVerifiedSandboxPayment(BookingPaymentOrder $order, array $payment): BookingPaymentOrder
    {
        $id = (string) ($payment['id'] ?? '');
        $amount = $payment['transaction_amount'] ?? null;
        $account = $order->mercadoPagoTestAccount()->where('business_id', $order->business_id)->first();
        abort_unless(app(MercadoPagoSandbox::class)->available() && $order->provider === 'mercado_pago_test' && $account
            && preg_match('/^\d{1,30}$/D', $id) && ($payment['live_mode'] ?? null) === false
            && ($payment['external_reference'] ?? null) === $order->reference
            && (string) ($payment['collector_id'] ?? '') === $account->seller_id
            && ($payment['currency_id'] ?? null) === $order->currency
            && (is_int($amount) || is_float($amount)) && abs($amount * 100 - $order->due_minor) < 0.00001, 422);
        $result = match ($payment['status'] ?? null) {
            'approved' => 'approved',
            'pending', 'in_process', 'authorized' => 'processing',
            'rejected', 'cancelled' => 'rejected',
            default => null,
        };
        if (! $result) {
            return $order;
        }

        return $this->applyResult($order, $result, 'mp-test:'.$account->id.':'.$id);
    }

    private function applyResult(BookingPaymentOrder $order, string $result, string $reference): BookingPaymentOrder
    {
        return DB::transaction(function () use ($order, $result, $reference) {
            $business = Business::query()->lockForUpdate()->findOrFail($order->business_id);
            $order = $business->bookingPaymentOrders()->lockForUpdate()->findOrFail($order->id);
            if (in_array($order->status, ['paid', 'review'], true)) {
                if ($result === 'approved') {
                    $order->movements()->firstOrCreate(['business_id' => $business->id, 'external_reference' => $reference], [
                        'kind' => 'unapplied', 'currency' => $order->currency, 'amount_minor' => $order->due_minor,
                    ]);
                }
                return $order;
            }
            $hold = $order->hold()->first();
            if ($result !== 'approved') {
                if ($order->expires_at?->isFuture() && in_array($order->status, ['pending', 'processing', 'rejected'], true)) {
                    $order->update(['status' => $result]);
                }

                return $order;
            }

            $late = ! $order->expires_at?->isFuture() || ! in_array($order->status, ['pending', 'processing', 'rejected'], true)
                || ($hold && ($hold->status !== 'active' || $hold->booking['timezone'] !== $business->timezone));
            $movement = $order->movements()->firstOrCreate(['business_id' => $business->id, 'external_reference' => $reference], [
                'kind' => 'online', 'currency' => $order->currency, 'amount_minor' => $order->due_minor,
            ]);
            if ($late || ($order->appointment_id && (! $order->appointment || $order->appointment->status === Appointment::STATUS_CANCELLED))) {
                $movement->update(['kind' => 'unapplied']);
                $order->update(['status' => 'review']);
                $hold?->update(['status' => 'released']);
                $this->expireRequest($order);

                return $order;
            }
            if ($hold) {
                try {
                    DB::transaction(function () use ($order, $hold, $business): void {
                        $hold->update(['status' => 'consumed']);
                        $attributes = $hold->booking;
                        $service = $business->services()->where('is_active', true)->find($attributes['service_id']);
                        $start = BookingTime::fromInstant($attributes['starts_at'], $business->timezone);
                        $end = $service ? BookingTime::finish($start, $service->duration_minutes) : null;
                        if (! $end || $end->toIso8601String() !== $attributes['end']) {
                            throw ValidationException::withMessages(['starts_at' => 'La duración del servicio cambió.']);
                        }
                        [$from, $until] = $this->availability->occupied($service, $start, $end);
                        if ($from->utc()->format('Y-m-d H:i:s') !== $hold->occupied_from || $until->utc()->format('Y-m-d H:i:s') !== $hold->occupied_until) {
                            throw ValidationException::withMessages(['starts_at' => 'Cambió el tiempo de preparación del servicio.']);
                        }
                        $attributes['starts_at'] = $start;
                        $appointment = app(BookingEngine::class)->createAppointment($business, $attributes, $order);
                        $order->update(['appointment_id' => $appointment->id]);
                        $order->bookingRequest()->where('business_id', $business->id)
                            ->where('status', BookingRequest::STATUS_AWAITING_PAYMENT)
                            ->update(['status' => BookingRequest::STATUS_ACCEPTED, 'appointment_id' => $appointment->id]);
                    });
                } catch (ValidationException|\Illuminate\Database\Eloquent\ModelNotFoundException $exception) {
                    $movement->update(['kind' => 'unapplied']);
                    $hold->update(['status' => 'released']);
                    $order->update(['status' => 'review']);
                    $this->expireRequest($order);

                    return $order;
                }
            }
            $order->update(['status' => 'paid']);
            if ($hold && $order->appointment && $order->provider === 'simulated') {
                DB::afterCommit(fn () => app(AppointmentNotificationService::class)->appointmentConfirmed($order->appointment));
            }

            return $order;
        }, 3);
    }

    public function expire(): int
    {
        $count = 0;
        BookingPaymentOrder::query()->whereIn('status', ['pending', 'processing', 'rejected'])
            ->where('expires_at', '<=', now('UTC'))->chunkById(100, function ($orders) use (&$count): void {
                foreach ($orders as $order) {
                    $count += DB::transaction(function () use ($order): int {
                        Business::withTrashed()->lockForUpdate()->findOrFail($order->business_id);
                        $current = BookingPaymentOrder::query()->lockForUpdate()->findOrFail($order->id);
                        if (! in_array($current->status, ['pending', 'processing', 'rejected'], true) || $current->expires_at?->isFuture()) {
                            return 0;
                        }
                        $current->update(['status' => 'expired']);
                        $current->hold()->where('status', 'active')->update(['status' => 'expired']);
                        $this->expireRequest($current);

                        return 1;
                    }, 3);
                }
            });

        return $count;
    }

    private function expireRequest(BookingPaymentOrder $order): void
    {
        $order->bookingRequest()->where('business_id', $order->business_id)
            ->where('status', BookingRequest::STATUS_AWAITING_PAYMENT)->update(['status' => BookingRequest::STATUS_EXPIRED]);
    }
}
