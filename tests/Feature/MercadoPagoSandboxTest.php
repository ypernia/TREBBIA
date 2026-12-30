<?php

namespace Tests\Feature;

use App\Http\Controllers\BookingPaymentController;
use App\Models\Business;
use App\Models\User;
use App\Services\BookingPayments;
use App\Support\BookingTime;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class MercadoPagoSandboxTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        config(['booking-payments.mercado_pago' => [
            'sandbox' => true, 'origin' => 'https://staging.example.com',
            'client_id' => '123', 'client_secret' => 'test-secret', 'webhook_secret' => 'webhook-test',
        ]]);
        $this->travelTo(now('UTC')->setDate(2026, 12, 28)->setTime(14, 0));
    }

    public function test_owner_authorizes_only_a_test_seller_and_token_is_encrypted(): void
    {
        [$business] = $this->business();
        Http::fake(['https://api.mercadopago.com/oauth/token' => Http::sequence()
            ->push(['user_id' => 55, 'access_token' => 'live-token', 'expires_in' => 3600, 'live_mode' => true])
            ->push(['user_id' => 55, 'access_token' => 'seller-test-token', 'expires_in' => 3600, 'live_mode' => false])]);
        foreach ([false, true] as $success) {
            $response = $this->post(route('booking-payments.mp.connect'))->assertRedirect();
            parse_str(parse_url($response->headers->get('Location'), PHP_URL_QUERY), $query);
            $url = route('booking-payments.mp.callback', ['state' => $query['state'], 'code' => 'authorization']);
            $this->get($url)->assertRedirect(route('booking-payments.index'));
            $this->assertSame($success, $business->mercadoPagoTestAccount()->exists());
            $this->get($url)->assertForbidden();
        }
        $account = $business->mercadoPagoTestAccount()->firstOrFail();
        $this->assertSame('seller-test-token', $account->access_token);
        $this->assertNotSame('seller-test-token', $account->getRawOriginal('access_token'));
        $this->assertArrayNotHasKey('access_token', $account->toArray());
        Http::assertSent(fn (Request $request) => $request['test_token'] === true && filled($request['code_verifier']));
    }

    public function test_checkout_and_verified_webhook_use_the_same_seller_and_reservation(): void
    {
        [$business, $service, $professional] = $this->business();
        $account = $business->mercadoPagoTestAccount()->create([
            'seller_id' => '55', 'access_token' => 'seller-test-token', 'expires_at' => now()->addHour(),
        ]);
        $business->bookingPaymentSetting()->update(['enabled' => true, 'provider' => 'mercado_pago_test']);
        $order = app(BookingPayments::class)->start($business, [
            'service_id' => $service->id, 'professional_id' => $professional->id,
            'starts_at' => BookingTime::local('2026-12-29', '11:00', 'America/Bogota'),
        ]);
        $payment = [
            'id' => 987, 'live_mode' => false, 'external_reference' => $order->reference, 'collector_id' => 55,
            'currency_id' => 'COP', 'transaction_amount' => 30000, 'status' => 'approved',
        ];
        Http::fake([
            'https://api.mercadopago.com/checkout/preferences' => Http::response([
                'id' => 'preference', 'collector_id' => 55, 'init_point' => 'https://www.mercadopago.com.co/checkout/v1/redirect',
            ]),
            'https://api.mercadopago.com/v1/payments/987' => Http::sequence()
                ->push([...$payment, 'transaction_amount' => 29999])
                ->push($payment)->push($payment),
        ]);
        $this->get(BookingPaymentController::link($order))->assertOk()->assertSee('Continuar a Mercado Pago');
        Http::assertNothingSent();
        $checkout = route('booking-payments.mp.checkout', ['reference' => $order->reference]);
        $this->post($checkout)->assertRedirect('https://www.mercadopago.com.co/checkout/v1/redirect');
        $this->post($checkout)->assertRedirect();
        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request) => $request->hasHeader('Authorization', 'Bearer seller-test-token')
            && $request['marketplace_fee'] === 0 && $request['items'][0]['unit_price'] === 30000
            && $request['external_reference'] === $order->reference);
        $this->get(route('booking-payments.mp.status', ['reference' => $order->reference, 'status' => 'approved']))->assertOk();
        $this->assertDatabaseCount('appointments', 0);
        $webhook = route('booking-payments.mp.webhook', ['account' => $account->id]).'?data.id=987';
        $this->postJson($webhook)->assertUnauthorized();
        $timestamp = now()->timestamp;
        $signature = hash_hmac('sha256', "id:987;request-id:hook-123;ts:{$timestamp};", 'webhook-test');
        $headers = ['x-request-id' => 'hook-123', 'x-signature' => "ts={$timestamp},v1={$signature}"];
        $this->postJson($webhook, [], $headers)->assertUnprocessable();
        $this->assertDatabaseCount('appointments', 0);
        $this->postJson($webhook, [], $headers)->assertOk();
        $this->postJson($webhook, [], $headers)->assertOk();
        $this->assertDatabaseCount('appointments', 1);
        $this->assertDatabaseCount('booking_payment_movements', 1);
        $this->assertSame('paid', $order->refresh()->status);
        Http::fake(['https://api.mercadopago.com/v1/payments/search*' => Http::response(['results' => [$payment]])]);
        $this->artisan('booking-payments:reconcile-test', ['reference' => $order->reference])->assertSuccessful();
        $this->assertDatabaseCount('booking_payment_movements', 1);
    }

    private function business(): array
    {
        $this->actingAs(User::factory()->create())->post(route('business.store'), [
            'name' => 'Vital Motion', 'industry' => 'Servicios profesionales', 'timezone' => 'America/Bogota',
        ]);
        $business = Business::firstOrFail();
        $business->bookingPaymentSetting()->create(['grant_mode' => 'courtesy', 'mode' => 'percent', 'deposit' => 3000]);
        $business->schedules()->updateOrCreate(['weekday' => 2, 'branch_id' => null], [
            'opens_at' => '08:00', 'closes_at' => '18:00', 'is_closed' => false,
        ]);
        $service = $business->services()->create([
            'name' => 'Servicio demo', 'price_type' => 'fixed', 'price_cents' => 10000000, 'duration_minutes' => 60, 'is_active' => true,
        ]);

        return [$business, $service, $business->professionals()->create(['name' => 'Profesional demo', 'is_active' => true])];
    }
}
