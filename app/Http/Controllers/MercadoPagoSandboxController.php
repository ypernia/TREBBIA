<?php

namespace App\Http\Controllers;

use App\Models\BookingPaymentOrder;
use App\Models\Business;
use App\Models\MercadoPagoTestAccount;
use App\Services\BookingPaymentPolicy;
use App\Services\BookingPayments;
use App\Services\MercadoPagoSandbox;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpException;

class MercadoPagoSandboxController extends Controller
{
    public function connect(Request $request, MercadoPagoSandbox $sandbox)
    {
        $business = $this->authorizedBusiness($request, $sandbox);
        $state = Str::random(64);
        $verifier = Str::random(64);
        $request->session()->put('mp_sandbox_oauth', [
            'business' => $business->id, 'user' => $request->user()->id, 'state' => $state,
            'verifier' => $verifier, 'expires' => now()->addMinutes(10)->timestamp,
        ]);
        $query = http_build_query([
            'client_id' => config('booking-payments.mercado_pago.client_id'),
            'state' => $state, 'response_type' => 'code', 'platform_id' => 'mp',
            'redirect_uri' => $sandbox->url('/pagos/mercado-pago/retorno'),
            'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='),
            'code_challenge_method' => 'S256',
        ], '', '&', PHP_QUERY_RFC3986);

        return redirect()->away('https://auth.mercadopago.com/authorization?'.$query);
    }

    public function callback(Request $request, MercadoPagoSandbox $sandbox)
    {
        $business = $this->authorizedBusiness($request, $sandbox);
        $attempt = $request->session()->pull('mp_sandbox_oauth');
        $state = $request->query('state');
        abort_unless($attempt && is_string($state) && hash_equals($attempt['state'], $state)
            && $attempt['business'] === $business->id && $attempt['user'] === $request->user()->id
            && $attempt['expires'] >= now()->timestamp, 403);
        $code = $request->query('code');
        if (! is_string($code) || $code === '' || strlen($code) > 1024) {
            return to_route('booking-payments.index')->withErrors(['payment' => 'No se recibió la autorización de prueba.']);
        }

        try {
            $account = $sandbox->exchange($code, $attempt['verifier']);
        } catch (ConnectionException|HttpException) {
            return to_route('booking-payments.index')->withErrors(['payment' => 'Mercado Pago no confirmó una conexión de prueba.']);
        }
        DB::transaction(function () use ($business, $account): void {
            $business = Business::whereKey($business->id)->lockForUpdate()->firstOrFail();
            $existing = $business->mercadoPagoTestAccount()->first();
            if (($existing && $existing->seller_id !== $account['seller_id'])
                || MercadoPagoTestAccount::where('seller_id', $account['seller_id'])->where('business_id', '!=', $business->id)->exists()) {
                abort(409, 'La cuenta vendedora de prueba ya está vinculada a otro negocio o esta empresa ya tiene otra cuenta.');
            }
            $business->mercadoPagoTestAccount()->updateOrCreate([], $account);
        });

        return to_route('booking-payments.index')->with('status', 'Cuenta de prueba de Mercado Pago vinculada.');
    }

    public function webhook(Request $request, int $account, MercadoPagoSandbox $sandbox, BookingPayments $payments)
    {
        abort_unless($sandbox->available(), 404);
        $raw = $request->server('QUERY_STRING', '');
        preg_match_all('/(?:^|&)data(?:\.|%2[eE])id=(\d{1,30})(?=&|$)/', $raw, $matches);
        $id = count($matches[1]) === 1 ? $matches[1][0] : null;
        $requestId = $request->header('x-request-id', '');
        $signature = $request->header('x-signature', '');
        preg_match('/(?:^|,)\s*ts=(\d{10,13})(?:,|$)/', $signature, $timestamp);
        preg_match('/(?:^|,)\s*v1=([a-f0-9]{64})(?:,|$)/', $signature, $digest);
        abort_unless($id && preg_match('/^[\w-]{1,150}$/D', $requestId) && isset($timestamp[1], $digest[1]), 401);
        $seconds = (int) $timestamp[1];
        $seconds = strlen($timestamp[1]) > 10 ? intdiv($seconds, 1000) : $seconds;
        abort_if(abs(now()->timestamp - $seconds) > 600, 401);
        $expected = hash_hmac('sha256', "id:{$id};request-id:{$requestId};ts:{$timestamp[1]};", config('booking-payments.mercado_pago.webhook_secret'));
        abort_unless(hash_equals($expected, $digest[1]), 401);
        $seller = MercadoPagoTestAccount::findOrFail($account);
        try {
            $payment = $sandbox->payment($seller, $id);
        } catch (ConnectionException) {
            abort(503);
        }
        abort_unless((string) ($payment['id'] ?? '') === $id, 422);
        $order = BookingPaymentOrder::query()->where('business_id', $seller->business_id)
            ->where('mercado_pago_test_account_id', $seller->id)
            ->where('reference', (string) ($payment['external_reference'] ?? ''))->first();
        if ($order) {
            $payments->applyVerifiedSandboxPayment($order, $payment);
        }

        return response()->noContent(200);
    }

    private function authorizedBusiness(Request $request, MercadoPagoSandbox $sandbox): Business
    {
        abort_unless($sandbox->available(), 404);
        $business = app('activeBusiness');
        $policy = app(BookingPaymentPolicy::class);
        $setting = $policy->setting($business);
        abort_unless($setting && $policy->allowed($business, $setting) && $request->user()->platform_role !== 'superadmin'
            && $business->businessUsers()->where('user_id', $request->user()->id)->where('role', 'owner')->where('is_active', true)->exists(), 403);

        return $business;
    }
}
