<!doctype html>
<html lang="es"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="referrer" content="no-referrer"><title>Pago de prueba · TREBBIA</title>
<style>body{font:1rem system-ui;background:#f3f8f5;color:#182c29}main{background:#fff;margin:3rem auto;padding:1.6rem;max-width:32rem;border-radius:16px}button{border:0;border-radius:8px;padding:.7rem;background:#245f57;color:#fff;margin:.2rem}</style>
</head><body><main>
    <x-trebbia-logo />
    <h1>Simulador de pago</h1>
    <p>Estado: <strong>{{ $order->statusLabel() }}</strong></p>
    <p>Total: COP {{ number_format($order->total_minor / 100, 2, ',', '.') }} · Pagar ahora: COP {{ number_format($order->due_minor / 100, 2, ',', '.') }}</p>
    @if ($order->appointment_id)<p>Cita #{{ $order->appointment_id }}</p>@endif
    @if ($order->expires_at?->isFuture() && in_array($order->status, ['pending', 'processing', 'rejected'], true))
        <form method="POST" action="{{ $action }}">
            @csrf
            <button name="result" value="approved">Simular aprobación</button>
            <button name="result" value="processing">Simular procesamiento</button>
            <button name="result" value="rejected">Simular rechazo</button>
        </form>
    @endif
</main></body></html>
