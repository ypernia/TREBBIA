<?php

namespace App\Http\Controllers;

use App\Models\BookingPaymentOrder;
use App\Models\BookingPaymentMovement;
use App\Models\Business;
use App\Models\BusinessUser;
use App\Models\PlatformAuditLog;
use App\Models\Plan;
use App\Models\Service;
use App\Services\BookingPaymentPolicy;
use App\Services\BookingPayments;
use App\Services\MercadoPagoSandbox;
use App\Support\BookingTime;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\URL;
use Illuminate\Validation\Rule;

class BookingPaymentController extends Controller
{
    public function platform(Business $business)
    {
        return view('booking-payments.platform', [
            'business' => $business,
            'setting' => $business->bookingPaymentSetting()->first(),
            'grants' => BookingPaymentPolicy::GRANTS,
        ]);
    }

    public function grant(Request $request, Business $business)
    {
        $data = $request->validate([
            'grant_mode' => ['required', Rule::in(array_keys(BookingPaymentPolicy::GRANTS))],
            'monthly_fee_cop' => ['nullable', 'required_if:grant_mode,addon', 'integer', 'min:1', 'max:1000000000'],
            'expires' => ['nullable', 'required_if:grant_mode,trial', 'date_format:Y-m-d', 'after_or_equal:today'],
            'reason' => ['required', 'string', 'max:300'],
        ]);
        DB::transaction(function () use ($business, $data, $request): void {
            $business = Business::query()->lockForUpdate()->findOrFail($business->id);
            $old = $business->bookingPaymentSetting()->first();
            $setting = $business->bookingPaymentSetting()->updateOrCreate([], [
                'grant_mode' => $data['grant_mode'],
                'monthly_fee_minor' => $data['grant_mode'] === 'addon' ? (int) $data['monthly_fee_cop'] * 100 : null,
                'grant_expires_at' => ! empty($data['expires']) && in_array($data['grant_mode'], ['trial', 'courtesy'], true)
                    ? BookingTime::local($data['expires'], '23:59:59', $business->timezone)->utc() : null,
                'enabled' => $data['grant_mode'] !== 'disabled' && ($old?->enabled ?? false),
            ]);
            PlatformAuditLog::record($request, 'booking_payments.grant_changed', $setting, [
                'previous' => $old?->only(['grant_mode', 'monthly_fee_minor', 'grant_expires_at']),
                'current' => $setting->only(['grant_mode', 'monthly_fee_minor', 'grant_expires_at']),
            ], $business->id, $data['reason']);
        });

        return back()->with('status', 'Asignación actualizada.');
    }

    public function index(Request $request, BookingPaymentPolicy $policy)
    {
        $business = $this->business($request, false);
        $setting = $policy->setting($business);
        abort_unless($setting && ($setting->grant_mode !== 'disabled' || $business->bookingPaymentOrders()->exists()), 404);

        return view('booking-payments.index', [
            'business' => $business, 'setting' => $setting, 'modes' => BookingPaymentPolicy::MODES,
            'canConfigure' => $this->isOwner($request, $business) && $policy->allowed($business, $setting),
            'simulator' => $policy->simulatorAvailable(),
            'mercadoPago' => app(MercadoPagoSandbox::class)->available(),
            'mercadoPagoLinked' => $policy->providerAvailable($business, 'mercado_pago_test'),
            'services' => $business->services()->where('price_type', Service::PRICE_FIXED)->orderBy('name')->get(),
            'rules' => $business->bookingServicePaymentRules()->get()->keyBy('service_id'),
            'orders' => $business->bookingPaymentOrders()->with(['appointment', 'movements'])->latest('id')->paginate(20),
            'collected' => BookingPaymentMovement::where('business_id', $business->id)
                ->whereIn('kind', ['online', 'in_person'])->sum('amount_minor'),
        ]);
    }

    public function configure(Request $request, BookingPaymentPolicy $policy)
    {
        $business = $this->business($request);
        $data = $this->policyInput($request, false) + $request->validate([
            'enabled' => ['required', 'boolean'],
            'provider' => ['nullable', Rule::in(['simulated', 'mercado_pago_test'])],
            'payment_minutes' => ['required', 'integer', 'between:5,1440'],
        ]);
        $enabled = (bool) $data['enabled'];
        DB::transaction(function () use ($business, $policy, $data, $enabled): void {
            $business = Business::query()->lockForUpdate()->findOrFail($business->id);
            $setting = $policy->setting($business);
            abort_unless($setting && $policy->allowed($business, $setting), 403);
            $provider = $data['provider'] ?? $setting->provider ?? 'simulated';
            if ($enabled && ! $policy->providerAvailable($business, $provider)) {
                throw \Illuminate\Validation\ValidationException::withMessages(['provider' => 'Conecta un proveedor de pruebas antes de activar el módulo.']);
            }
            $business->bookingPaymentSetting()->updateOrCreate([], [
                ...$data, 'grant_mode' => $setting->grant_mode, 'provider' => $provider,
            ]);
        });

        return back()->with('status', 'Política general guardada.');
    }

    public function service(Request $request, Service $service, BookingPaymentPolicy $policy)
    {
        $business = $this->business($request);
        abort_unless((int) $service->business_id === $business->id && $service->price_type === Service::PRICE_FIXED, 404);
        $data = $this->policyInput($request, true);
        DB::transaction(function () use ($business, $service, $policy, $data): void {
            $business = Business::query()->lockForUpdate()->findOrFail($business->id);
            $service = $business->services()->where('price_type', Service::PRICE_FIXED)->findOrFail($service->id);
            $setting = $policy->setting($business);
            abort_unless($setting && $policy->allowed($business, $setting), 403);
            if ($data['mode'] === 'fixed' && $data['deposit'] > $service->price_cents) {
                throw \Illuminate\Validation\ValidationException::withMessages(['deposit' => 'El anticipo no puede superar el precio del servicio.']);
            }
            $rule = $business->bookingServicePaymentRules()->where('service_id', $service->id);
            if ($data['mode'] === 'inherit') {
                $rule->delete();
            } else {
                $business->bookingServicePaymentRules()->updateOrCreate(['service_id' => $service->id], $data);
            }
        });

        return back()->with('status', 'Política del servicio guardada.');
    }

    public static function link(BookingPaymentOrder $order): string
    {
        if ($order->provider === 'mercado_pago_test') {
            return app(MercadoPagoSandbox::class)->url(route('booking-payments.checkout', [
                'reference' => $order->reference,
            ], false));
        }

        return app(\App\Services\SimulatedBookingPaymentProvider::class)->checkoutUrl($order);
    }

    public function plan(Request $request, Plan $plan)
    {
        $data = $request->validate(['included' => ['required', 'boolean'], 'reason' => ['required', 'string', 'max:300']]);
        DB::transaction(function () use ($plan, $request, $data): void {
            $plan = Plan::query()->lockForUpdate()->findOrFail($plan->id);
            $previous = (bool) $plan->includes_booking_payments;
            $plan->forceFill(['includes_booking_payments' => (bool) $data['included']])->save();
            PlatformAuditLog::record($request, 'booking_payments.plan_changed', $plan, [
                'previous' => $previous, 'current' => (bool) $data['included'],
            ], null, $data['reason']);
        });

        return back()->with('status', 'Capacidad de recaudos actualizada.');
    }

    public function checkout(Request $request, string $reference, BookingPaymentPolicy $policy, MercadoPagoSandbox $sandbox)
    {
        abort_unless($request->hasValidSignature() || $sandbox->available(), 403);
        $order = BookingPaymentOrder::where('reference', $reference)->firstOrFail();
        if ($order->provider === 'mercado_pago_test') {
            return $this->sandboxStatus($reference, $sandbox);
        }
        abort_unless($request->hasValidSignature(), 403);
        abort_unless($order->provider === 'simulated' && $policy->simulatorAvailable(), 404);

        return view('booking-payments.checkout', [
            'order' => $order,
            'action' => URL::temporarySignedRoute('booking-payments.simulate', now()->addHour(), ['reference' => $reference]),
        ]);
    }

    public function openSandboxCheckout(string $reference, MercadoPagoSandbox $sandbox)
    {
        abort_unless($sandbox->available(), 404);
        $order = BookingPaymentOrder::where('provider', 'mercado_pago_test')->where('reference', $reference)->firstOrFail();
        try {
            return redirect()->away($sandbox->checkout($order, route('booking-payments.mp.status', ['reference' => $reference], false)));
        } catch (\Illuminate\Http\Client\ConnectionException) {
            abort(503, 'Mercado Pago no respondió. Vuelve a intentar.');
        }
    }

    public function sandboxStatus(string $reference, MercadoPagoSandbox $sandbox)
    {
        abort_unless($sandbox->available(), 404);
        $order = BookingPaymentOrder::where('provider', 'mercado_pago_test')->where('reference', $reference)->firstOrFail();

        return response()->view('booking-payments.sandbox-status', ['order' => $order])->header('Cache-Control', 'no-store');
    }

    public function simulate(Request $request, string $reference, BookingPayments $payments, BookingPaymentPolicy $policy)
    {
        abort_unless($policy->simulatorAvailable(), 404);
        $data = $request->validate(['result' => ['required', Rule::in(['processing', 'rejected', 'approved'])]]);
        $order = BookingPaymentOrder::where('provider', 'simulated')->where('reference', $reference)->firstOrFail();
        $payments->simulate($order, $data['result']);

        return redirect()->to(self::link($order));
    }

    public function recordInPerson(Request $request, int $order)
    {
        $business = $this->business($request, false);
        $data = $request->validate([
            'amount_cop' => ['required', 'integer', 'min:1', 'max:1000000000'],
            'operation' => ['required', 'uuid'],
        ]);
        DB::transaction(function () use ($request, $business, $order, $data): void {
            Business::query()->lockForUpdate()->findOrFail($business->id);
            $payment = $business->bookingPaymentOrders()->lockForUpdate()->findOrFail($order);
            $reference = 'in-person:'.$data['operation'];
            if ($payment->movements()->where('external_reference', $reference)->exists()) {
                return;
            }
            $amount = (int) $data['amount_cop'] * 100;
            $balance = $payment->balanceMinor();
            if ($balance === null || $amount > $balance || $payment->status === 'review'
                || ($payment->policy['mode'] === 'optional' && in_array($payment->status, ['pending', 'processing', 'rejected'], true))) {
                throw \Illuminate\Validation\ValidationException::withMessages(['amount_cop' => 'No se puede aplicar ese importe. Comprueba el saldo y los intentos online pendientes.']);
            }
            $payment->movements()->create([
                'business_id' => $business->id, 'recorded_by' => $request->user()->id,
                'external_reference' => $reference, 'kind' => 'in_person', 'amount_minor' => $amount,
                'currency' => $payment->currency,
            ]);
            if ($amount === $balance) {
                $payment->update(['status' => 'paid']);
            }
        }, 3);

        return back()->with('status', 'Pago presencial registrado.');
    }

    private function business(Request $request, bool $ownerOnly = true): Business
    {
        $business = app('activeBusiness');
        $roles = $ownerOnly ? [BusinessUser::ROLE_OWNER] : [BusinessUser::ROLE_OWNER, BusinessUser::ROLE_ADMIN];
        abort_unless($request->user()->platform_role !== 'superadmin' && $business->businessUsers()
            ->where('user_id', $request->user()->id)->where('is_active', true)->whereIn('role', $roles)->exists(), 403);

        return $business;
    }

    private function isOwner(Request $request, Business $business): bool
    {
        return $business->businessUsers()->where('user_id', $request->user()->id)->where('is_active', true)
            ->where('role', BusinessUser::ROLE_OWNER)->exists();
    }

    private function policyInput(Request $request, bool $inherit): array
    {
        $modes = array_keys(BookingPaymentPolicy::MODES);
        $data = $request->validate([
            'mode' => ['required', Rule::in($inherit ? [...$modes, 'inherit'] : $modes)],
            'deposit' => ['nullable', 'required_if:mode,fixed,percent', 'integer', 'min:1',
                $request->input('mode') === 'percent' ? 'max:100' : 'max:1000000000'],
        ]);

        return ['mode' => $data['mode'], 'deposit' => in_array($data['mode'], ['fixed', 'percent'], true) ? (int) $data['deposit'] * 100 : null];
    }
}
