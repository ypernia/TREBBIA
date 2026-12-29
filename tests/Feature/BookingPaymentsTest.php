<?php

namespace Tests\Feature;

use App\Http\Controllers\BookingPaymentController;
use App\Models\Appointment;
use App\Models\BookingPaymentOrder;
use App\Models\BookingRequest;
use App\Models\Business;
use App\Models\BusinessSchedule;
use App\Models\User;
use App\Services\BookingEngine;
use App\Services\BookingPayments;
use App\Support\BookingTime;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\URL;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class BookingPaymentsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['booking-payments.simulator' => true]);
        $this->travelTo(now('UTC')->setDate(2026, 12, 28)->setTime(14, 0));
    }

    public function test_required_payment_holds_preparation_time_and_freezes_price(): void
    {
        [, $business, $attributes] = $this->setupBusiness();
        $payments = app(BookingPayments::class);
        $order = $payments->start($business, $attributes);
        $this->assertInstanceOf(BookingPaymentOrder::class, $order);
        $this->assertEquals(3000000, $order->due_minor);
        $this->assertEquals($order->id, $payments->start($business, $attributes)->id);
        $this->assertDatabaseCount('appointments', 0);
        $this->assertSame('2026-12-29 15:50:00', $order->hold->occupied_from);
        $this->assertSame('2026-12-29 17:10:00', $order->hold->occupied_until);

        try {
            app(BookingEngine::class)->createAppointment($business, [
                ...$attributes, 'starts_at' => $attributes['starts_at']->addHour(), 'source_reference' => 'competing',
                'source_channel' => Appointment::SOURCE_WHATSAPP,
            ]);
            $this->fail('El tiempo de preparación debe ocupar la agenda.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('starts_at', $exception->errors());
        }

        $business->services()->whereKey($attributes['service_id'])->update(['price_cents' => 15000000]);
        $paid = $payments->simulate($order, 'approved');
        $payments->simulate($order, 'approved');
        $this->assertSame('paid', $paid->status);
        $this->assertSame(10000000, $paid->appointment->agreed_price_minor);
        $this->assertDatabaseCount('booking_payment_movements', 1);
        $this->assertDatabaseCount('manual_payments', 0);
    }

    public function test_expiry_releases_slot_and_late_approval_does_not_create_a_second_appointment(): void
    {
        [, $business, $attributes] = $this->setupBusiness();
        $payments = app(BookingPayments::class);
        $order = $payments->start($business, $attributes);
        $payments->simulate($order, 'processing');
        $this->travel(16)->minutes();

        app(BookingEngine::class)->createAppointment($business, [...$attributes, 'source_reference' => 'new']);
        $this->artisan('booking-payments:expire')->assertSuccessful();
        $this->assertSame('expired', $order->refresh()->status);
        $this->assertSame('review', $payments->simulate($order, 'approved')->status);
        $this->assertDatabaseCount('appointments', 1);
        $this->assertDatabaseCount('booking_payment_movements', 1);
    }

    public function test_manual_acceptance_creates_hold_only_after_approval(): void
    {
        [$owner, $business, $attributes] = $this->setupBusiness();
        $request = app(BookingEngine::class)->createBookingRequest($business, $attributes);
        $this->assertDatabaseCount('booking_payment_orders', 0);
        $this->actingAs($owner)->patch(route('booking-requests.accept', $request))
            ->assertRedirect(route('agenda.index', ['date' => '2026-12-29']));
        $this->assertSame(BookingRequest::STATUS_AWAITING_PAYMENT, $request->refresh()->status);
        $order = $business->bookingPaymentOrders()->firstOrFail();
        $this->get(BookingPaymentController::link($order))->assertOk()->assertSee('Simulador de pago');
        $this->post(URL::temporarySignedRoute('booking-payments.simulate', now()->addHour(), ['reference' => $order->reference]), [
            'result' => 'approved',
        ])->assertRedirect();
        $this->assertSame(BookingRequest::STATUS_ACCEPTED, $request->refresh()->status);
        $this->assertNotNull($request->appointment_id);
        $this->get(route('booking-payments.index'))->assertOk()->assertSee('Anticipo recibido');
    }

    public function test_permissions_isolation_and_signed_checkout(): void
    {
        [$owner, $business, $attributes] = $this->setupBusiness();
        [$other, $otherBusiness, $otherAttributes] = $this->setupBusiness('Otro negocio');
        $order = app(BookingPayments::class)->start($business, $attributes);
        $this->actingAs($other)->get(route('booking-payments.index'))->assertOk()->assertSee('Aún no hay órdenes');
        $this->put(route('booking-payments.service', $attributes['service_id']), ['mode' => 'full'])->assertNotFound();
        $this->put(route('admin.booking-payments.grant', $business), ['grant_mode' => 'disabled'])->assertForbidden();
        $this->get(route('booking-payments.checkout', ['reference' => $order->reference]))->assertForbidden();
        $this->assertDatabaseMissing('booking_payment_orders', ['business_id' => $otherBusiness->id]);
        $admin = User::factory()->create();
        $admin->forceFill(['platform_role' => 'superadmin', 'platform_access_enabled_at' => now()])->save();
        $this->actingAs($admin)->get(route('admin.booking-payments.edit', $business))->assertOk();
        $this->put(route('admin.booking-payments.grant', $business), [
            'grant_mode' => 'addon', 'monthly_fee_cop' => 15000, 'reason' => 'Validar asignación',
        ])->assertRedirect();
        $this->assertDatabaseHas('booking_payment_settings', ['business_id' => $business->id, 'monthly_fee_minor' => 1500000]);
        $this->assertDatabaseHas('platform_audit_logs', ['business_id' => $business->id, 'action' => 'booking_payments.grant_changed']);
    }

    public function test_service_override_can_make_payment_optional_and_disabled_tenant_uses_legacy_flow(): void
    {
        [$owner, $business, $attributes] = $this->setupBusiness();
        $this->actingAs($owner)->put(route('booking-payments.service', $attributes['service_id']), ['mode' => 'optional'])->assertRedirect();
        $this->assertInstanceOf(Appointment::class, app(BookingPayments::class)->start($business, $attributes));
        $this->assertDatabaseCount('booking_payment_holds', 0);
        $this->assertDatabaseCount('booking_payment_orders', 1);
        $business->bookingPaymentSetting()->update(['enabled' => false]);
        $this->assertInstanceOf(Appointment::class, app(BookingPayments::class)->start($business, [
            ...$attributes, 'starts_at' => $attributes['starts_at']->addHours(2), 'source_reference' => 'no-module',
        ]));
        $this->assertDatabaseCount('booking_payment_orders', 1);
    }

    public function test_presential_balance_is_auditable_and_duplicate_submission_is_safe(): void
    {
        [$owner, $business, $attributes] = $this->setupBusiness();
        $order = app(BookingPayments::class)->start($business, $attributes);
        app(BookingPayments::class)->simulate($order, 'approved');
        $data = ['amount_cop' => 70000, 'operation' => (string) \Illuminate\Support\Str::uuid()];
        $this->actingAs($owner)->post(route('booking-payments.in-person', $order), $data)->assertRedirect();
        $this->post(route('booking-payments.in-person', $order), $data)->assertRedirect();
        $this->assertSame(0, $order->refresh()->balanceMinor());
        $this->assertDatabaseHas('booking_payment_movements', ['booking_payment_order_id' => $order->id, 'kind' => 'in_person', 'recorded_by' => $owner->id]);
        $this->assertDatabaseCount('booking_payment_movements', 2);
        $this->post(route('booking-payments.in-person', $order), [...$data, 'operation' => (string) \Illuminate\Support\Str::uuid()])
            ->assertSessionHasErrors('amount_cop');
    }

    public function test_public_automatic_booking_reaches_checkout_before_creating_appointment(): void
    {
        [, $business, $attributes] = $this->setupBusiness();
        $business->settings()->update(['public_booking_settings' => [
            'allow_public_booking' => true, 'require_manual_confirmation' => false,
        ]]);
        $response = $this->post(route('public-booking.store', $business), [
            'date' => '2026-12-29', 'starts_at' => '11:00', 'client_name' => 'Persona de prueba',
            'client_email' => 'paciente@example.com', 'service_id' => $attributes['service_id'],
            'professional_id' => $attributes['professional_id'],
        ]);
        $order = $business->bookingPaymentOrders()->firstOrFail();
        $link = BookingPaymentController::link($order);
        $response->assertRedirect($link);
        $this->assertDatabaseCount('appointments', 0);
        config(['booking-payments.simulator' => false]);
        $this->get($link)->assertNotFound();
    }

    private function setupBusiness(string $name = 'Vital Motion'): array
    {
        $owner = User::factory()->create();
        $this->actingAs($owner)->post(route('business.store'), [
            'name' => $name, 'industry' => 'Servicios profesionales', 'timezone' => 'America/Bogota',
        ]);
        $business = Business::where('name', $name)->firstOrFail();
        $business->settings()->firstOrCreate([])->update(['booking_notice_minutes' => 0]);
        BusinessSchedule::updateOrCreate(['business_id' => $business->id, 'branch_id' => null, 'weekday' => 2], [
            'opens_at' => '08:00', 'closes_at' => '18:00', 'is_closed' => false,
        ]);
        $service = $business->services()->create([
            'name' => 'Valoración', 'duration_minutes' => 60, 'price_cents' => 10000000, 'price_type' => 'fixed',
            'preparation_before' => 10, 'preparation_after' => 10, 'is_active' => true,
        ]);
        $professional = $business->professionals()->create(['name' => 'Valeria', 'is_active' => true]);
        $business->bookingPaymentSetting()->create([
            'grant_mode' => 'courtesy', 'provider' => 'simulated', 'mode' => 'percent', 'deposit' => 3000, 'enabled' => true,
        ]);

        return [$owner, $business, [
            'service_id' => $service->id, 'professional_id' => $professional->id,
            'starts_at' => BookingTime::local('2026-12-29', '11:00', $business->timezone),
            'source_channel' => Appointment::SOURCE_PUBLIC_BOOKING, 'source_reference' => 'test-reference',
        ]];
    }
}
