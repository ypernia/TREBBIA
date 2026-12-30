<?php

namespace App\Services;

use App\Models\BookingPaymentOrder;
use App\Models\MercadoPagoTestAccount;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

class MercadoPagoSandbox
{
    public function available(): bool
    {
        $origin = parse_url((string) config('booking-payments.mercado_pago.origin'));

        return app()->environment('local', 'testing', 'staging')
            && config('booking-payments.mercado_pago.sandbox')
            && filled(config('booking-payments.mercado_pago.client_id'))
            && filled(config('booking-payments.mercado_pago.client_secret'))
            && filled(config('booking-payments.mercado_pago.webhook_secret'))
            && ($origin['scheme'] ?? null) === 'https' && filled($origin['host'] ?? null)
            && ! isset($origin['user']) && ! isset($origin['pass']) && ! isset($origin['query']) && ! isset($origin['fragment'])
            && in_array($origin['path'] ?? '', ['', '/'], true);
    }

    public function url(string $path): string
    {
        return rtrim(config('booking-payments.mercado_pago.origin'), '/').$path;
    }

    public function exchange(string $code, string $verifier): array
    {
        $response = $this->api()->post('/oauth/token', [
            'grant_type' => 'authorization_code',
            'client_id' => config('booking-payments.mercado_pago.client_id'),
            'client_secret' => config('booking-payments.mercado_pago.client_secret'),
            'redirect_uri' => $this->url('/pagos/mercado-pago/retorno'),
            'code' => $code, 'code_verifier' => $verifier, 'test_token' => true,
        ]);
        $data = $response->json();
        abort_unless($response->successful() && is_array($data) && ($data['live_mode'] ?? null) === false
            && preg_match('/^\d{1,32}$/D', (string) ($data['user_id'] ?? ''))
            && is_string($data['access_token'] ?? null) && filled($data['access_token'])
            && (int) ($data['expires_in'] ?? 0) > 0, 422, 'Mercado Pago no devolvió una autorización de prueba válida.');

        return [
            'seller_id' => (string) $data['user_id'], 'access_token' => $data['access_token'],
            'expires_at' => now('UTC')->addSeconds((int) $data['expires_in']),
        ];
    }

    public function checkout(BookingPaymentOrder $order, string $returnPath): string
    {
        abort_unless($this->available(), 404);

        return DB::transaction(function () use ($order, $returnPath): string {
            $order = BookingPaymentOrder::query()->lockForUpdate()->findOrFail($order->id);
            abort_unless($order->provider === 'mercado_pago_test' && $order->expires_at?->isFuture()
                && in_array($order->status, ['pending', 'processing', 'rejected'], true), 409, 'La orden ya no admite pagos.');
            $account = $order->mercadoPagoTestAccount()->where('business_id', $order->business_id)->firstOrFail();
            abort_unless($account->expires_at->isFuture(), 409, 'La conexión de prueba requiere una nueva autorización.');
            if ($order->external_checkout_url) {
                return $order->external_checkout_url;
            }

            $back = $this->url($returnPath);
            $response = $this->api($account)->post('/checkout/preferences', [
                'items' => [[
                    'id' => $order->reference, 'title' => 'Reserva TREBBIA de prueba', 'quantity' => 1,
                    'currency_id' => $order->currency, 'unit_price' => $order->due_minor / 100,
                ]],
                'external_reference' => $order->reference,
                'marketplace_fee' => 0,
                'expires' => true,
                'expiration_date_to' => $order->expires_at->format('Y-m-d\TH:i:s.vP'),
                'notification_url' => $this->url('/webhooks/mercado-pago/pruebas/'.$account->id).'?source_news=webhooks',
                'back_urls' => array_fill_keys(['success', 'pending', 'failure'], $back),
                'payment_methods' => ['excluded_payment_types' => [['id' => 'ticket']]],
            ]);
            $data = $response->json();
            abort_unless($response->successful() && is_array($data), 502, 'Mercado Pago no generó el checkout de prueba.');
            $url = $data['init_point'] ?? '';
            $host = is_string($url) ? parse_url($url, PHP_URL_HOST) : null;
            abort_unless(is_string($url) && str_starts_with($url, 'https://')
                && ($host === 'www.mercadopago.com.co' || $host === 'www.mercadopago.com')
                && (string) ($data['collector_id'] ?? '') === $account->seller_id
                && is_string($data['id'] ?? null) && filled($data['id']), 502, 'El checkout de prueba no se pudo verificar.');
            $order->forceFill(['external_checkout_id' => $data['id'], 'external_checkout_url' => $url])->save();

            return $url;
        });
    }

    public function payment(MercadoPagoTestAccount $account, string $id): array
    {
        abort_unless($account->expires_at->isFuture(), 503);
        $response = $this->api($account)->get('/v1/payments/'.$id);
        abort_unless($response->successful() && is_array($response->json()), 502);

        return $response->json();
    }

    public function paymentsFor(BookingPaymentOrder $order): array
    {
        abort_unless($this->available() && $order->provider === 'mercado_pago_test', 404);
        $account = $order->mercadoPagoTestAccount()->where('business_id', $order->business_id)->firstOrFail();
        abort_unless($account->expires_at->isFuture(), 503);
        $response = $this->api($account)->get('/v1/payments/search', [
            'external_reference' => $order->reference, 'limit' => 50,
        ]);
        $results = $response->json('results');
        abort_unless($response->successful() && is_array($results), 502);

        return $results;
    }

    private function api(?MercadoPagoTestAccount $account = null): PendingRequest
    {
        $client = Http::baseUrl('https://api.mercadopago.com')->acceptJson()
            ->connectTimeout(3)->timeout(6)->withoutRedirecting();

        return $account ? $client->withToken($account->access_token) : $client;
    }
}
