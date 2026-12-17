<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title>Mi calendario | TREBBIA</title>
    @if (file_exists(public_path('build/manifest.json')) || file_exists(public_path('hot')))
        @vite(['resources/css/app.css', 'resources/js/app.js'])
    @endif
</head>
<body class="min-h-screen bg-[#f6f7f4] text-[#18211f]">
    <main class="mx-auto max-w-xl px-4 py-12">
        <section class="trebbia-card space-y-4 p-5 sm:p-8">
            @if ($confirmed)
                @php
                    $start = $appointment->localStart($business->timezone);
                    $end = $appointment->localEnd($business->timezone);
                @endphp
                <h1 class="text-2xl font-bold">Agregar a mi calendario</h1>
                <p>{{ $start->format('d/m/Y H:i') }} – {{ $end->format($start->isSameDay($end) ? 'H:i' : 'd/m/Y H:i') }}</p>
                <p class="text-sm text-[#53615d]">Hora del negocio · {{ $business->timezone }}</p>
                <div class="flex flex-wrap gap-2">
                    <a class="trebbia-button" href="{{ \App\Support\AppointmentCalendar::googleUrl($business, $appointment) }}" rel="noreferrer">Google Calendar</a>
                    <a class="trebbia-button trebbia-button-secondary" href="{{ \App\Support\AppointmentCalendar::link($business, $appointment, download: true) }}">Descargar archivo .ics</a>
                </div>
                <p class="text-sm text-[#53615d]">Abre el archivo .ics en Apple Calendar, Outlook u otro calendario compatible. Si la cita cambia o se cancela, actualiza manualmente el evento que guardaste.</p>
            @elseif ($appointment->trashed() || $appointment->status === \App\Models\Appointment::STATUS_CANCELLED)
                <h1 class="text-2xl font-bold">Cita cancelada</h1>
                <p>Si guardaste esta cita en tu calendario, puedes retirar el evento.</p>
            @else
                <h1 class="text-2xl font-bold">Calendario no disponible</h1>
                <p>Solo las citas confirmadas se pueden agregar al calendario.</p>
            @endif
        </section>
    </main>
</body>
</html>
