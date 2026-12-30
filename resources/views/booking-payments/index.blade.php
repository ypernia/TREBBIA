@extends('layouts.app')
@section('title', 'Pagos y recaudos | TREBBIA')
@section('page-title', 'Pagos y recaudos')
@section('eyebrow', $business->name)
@section('content')
@include('partials.errors')
@if (session('status'))
    <p class="trebbia-card mb-4 p-4" role="status">{{ session('status') }}</p>
@endif
@if ($canConfigure)
@if ($mercadoPago)
    <form method="POST" action="{{ route('booking-payments.mp.connect') }}" class="trebbia-card mb-5 space-y-3 p-5">
        @csrf
        <h2 class="text-lg font-bold">Mercado Pago · Ambiente de prueba</h2>
        <p>{{ $mercadoPagoLinked ? 'Cuenta vendedora de prueba vinculada.' : 'Autoriza la cuenta vendedora de prueba de este negocio.' }}</p>
        <button class="trebbia-button trebbia-button-secondary">{{ $mercadoPagoLinked ? 'Renovar autorización' : 'Conectar cuenta de prueba' }}</button>
    </form>
@endif
<div class="mb-5 grid gap-5 lg:grid-cols-2">
    <form class="trebbia-card space-y-4 p-5" method="POST" action="{{ route('booking-payments.configure') }}">
        @csrf @method('PUT')
        <h2 class="text-lg font-bold">Política general</h2>
        @if ($mercadoPago || $simulator)
            <label class="block">Proveedor de pruebas
                <select class="trebbia-input" name="provider">
                    @if ($simulator)<option value="simulated" @selected($setting->provider === 'simulated')>Simulador interno</option>@endif
                    @if ($mercadoPago)<option value="mercado_pago_test" @selected($setting->provider === 'mercado_pago_test')>Mercado Pago</option>@endif
                </select>
            </label>
        @endif
        @include('booking-payments.rule', ['options' => $modes, 'selected' => $setting->mode, 'deposit' => $setting->deposit])
        <label class="block">Tiempo para pagar (minutos)
            <input class="trebbia-input" name="payment_minutes" type="number" min="5" max="1440" required value="{{ $setting->payment_minutes }}">
        </label>
        <label class="block">Activación operativa
            <select class="trebbia-input" name="enabled">
                <option value="0">Desactivado</option>
                @if ($simulator || $mercadoPagoLinked)<option value="1" @selected($setting->enabled)>Activo en pruebas</option>@endif
            </select>
        </label>
        @unless ($simulator || $mercadoPago)<p class="text-sm text-slate-600">La vinculación con Mercado Pago requiere un entorno de pruebas configurado.</p>@endunless
        <button class="trebbia-button">Guardar política general</button>
    </form>
    <section class="trebbia-card space-y-3 p-5">
        <h2 class="text-lg font-bold">Excepciones por servicio</h2>
        @forelse ($services as $service)
            @php($rule = $rules->get($service->id))
            <details class="rounded-lg border p-3">
                <summary class="cursor-pointer font-semibold">{{ $service->name }}</summary>
                <form method="POST" action="{{ route('booking-payments.service', $service) }}" class="mt-3 space-y-3">
                    @csrf @method('PUT')
                    @include('booking-payments.rule', ['options' => ['inherit' => 'Usar política general'] + $modes, 'selected' => $rule?->mode ?? 'inherit', 'deposit' => $rule?->deposit])
                    <button class="trebbia-button trebbia-button-secondary">Guardar excepción</button>
                </form>
            </details>
        @empty
            <p>Agrega un servicio de precio fijo para crear una excepción.</p>
        @endforelse
    </section>
</div>
@endif
<section class="trebbia-card overflow-x-auto p-5">
    <h2 class="mb-3 text-lg font-bold">Órdenes de cobro</h2>
    <p class="mb-3 text-sm">Recaudos registrados · COP {{ number_format($collected / 100, 2, ',', '.') }}</p>
    <table class="w-full text-left text-sm">
        <thead><tr><th>Referencia</th><th>Cita</th><th>Estado</th><th>Total COP</th><th>Anticipo COP</th><th>Saldo COP</th><th>Acción</th></tr></thead>
        <tbody>
        @forelse ($orders as $order)
            <tr class="border-t"><td class="py-3">#{{ $order->id }}</td><td>{{ $order->appointment_id ?? 'Por confirmar' }}</td>
            <td>{{ $order->statusLabel() }}</td><td>{{ number_format($order->total_minor / 100, 2, ',', '.') }}</td>
            <td>{{ number_format($order->due_minor / 100, 2, ',', '.') }}</td>
            <td>{{ $order->balanceMinor() === null ? '—' : number_format($order->balanceMinor() / 100, 2, ',', '.') }}</td>
            <td>
                @if ((($simulator && $order->provider === 'simulated') || ($mercadoPago && $order->provider === 'mercado_pago_test')) && $order->expires_at?->isFuture() && in_array($order->status, ['pending', 'processing', 'rejected'], true))
                    <a class="font-semibold text-[#0f5f59]" href="{{ \App\Http\Controllers\BookingPaymentController::link($order) }}">Abrir pago de prueba</a>
                @endif
                @if ($order->balanceMinor() > 0 && ($order->policy['mode'] !== 'optional' || in_array($order->status, ['expired', 'paid'], true)) && $order->status !== 'review' && $activeSubscription->hasOperationalAccess())
                    <form method="POST" action="{{ route('booking-payments.in-person', $order) }}" class="my-2 flex items-center gap-2">
                        @csrf
                        <input type="hidden" name="operation" value="{{ \Illuminate\Support\Str::uuid() }}">
                        <input aria-label="Monto presencial en pesos COP" placeholder="Pesos COP" class="trebbia-input max-w-32" type="number" min="1" required name="amount_cop">
                        <button class="trebbia-button trebbia-button-secondary">Registrar presencial</button>
                    </form>
                @endif
            </td></tr>
        @empty
            <tr><td colspan="7" class="py-4">Aún no hay órdenes de cobro.</td></tr>
        @endforelse
        </tbody>
    </table>
    <div class="mt-4">{{ $orders->links() }}</div>
</section>
@endsection
