<!doctype html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="referrer" content="no-referrer">
    <title>Pago de prueba · TREBBIA</title>
    <style>
        body { font: 1rem system-ui; background: #f3f8f5; color: #182c29; }
        main { background: white; margin: 3rem auto; padding: 1.6rem; max-width: 32rem; border-radius: 16px; }
        button { padding: .8rem; border: 0; border-radius: 8px; color: white; background: #245f57; cursor: pointer; }
    </style>
</head>
<body><main>
    <x-trebbia-logo />
    <h1>Pago de prueba</h1>
    <p>Usa una cuenta compradora y un medio de pago de prueba de Mercado Pago.</p>
    <p>Estado registrado por TREBBIA: <strong>{{ $order->statusLabel() }}</strong></p>
    <p>Valor de prueba: <strong>COP {{ number_format($order->due_minor / 100, 2, ',', '.') }}</strong></p>
    @if ($order->appointment_id)
        <p>Cita #{{ $order->appointment_id }}</p>
    @endif
    @if ($order->expires_at?->isFuture() && in_array($order->status, ['pending', 'processing', 'rejected'], true))
        <p>Si acabas de pagar, actualiza esta página para consultar la confirmación.</p>
        <form method="POST" action="{{ route('booking-payments.mp.checkout', ['reference' => $order->reference]) }}">
            @csrf
            <button>Continuar a Mercado Pago</button>
        </form>
    @endif
</main></body>
</html>
