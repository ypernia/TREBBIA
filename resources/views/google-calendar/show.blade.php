@extends('layouts.app')

@section('title', 'Mi calendario | TREBBIA')
@section('eyebrow', $business->name)
@section('page-title', 'Calendarios externos')

@section('content')
    <a class="trebbia-button trebbia-button-secondary mb-4" href="{{ route('work-calendar.index') }}">Volver a Mi calendario</a>
    <section class="trebbia-card max-w-2xl space-y-4 p-5 sm:p-6">
        @include('partials.errors')
        <h2 class="text-xl font-bold">Google Calendar</h2>
        <p class="text-sm">{{ $professional->name }} · {{ match ($connection?->status) {
            'connected' => 'Conectado',
            'reconnect' => 'Requiere reconexión',
            default => 'Sin conectar',
        } }}</p>
        <p>Las citas confirmadas se guardan en un calendario separado llamado «Citas TREBBIA». Los eventos privados muestran el horario y el título «Cita programada».</p>
        @if (!$configured)
            <p>La conexión estará disponible cuando TREBBIA configure Google Calendar.</p>
        @elseif ($connection?->status === 'connected')
            <p role="status">{{ $pending ? trans_choice(':count operación pendiente|:count operaciones pendientes', $pending) : 'Sin operaciones pendientes' }}</p>
            <form method="POST" action="{{ route('google-calendar.preferences') }}" class="grid gap-3">
                @csrf
                @method('PATCH')
                <label for="reminder_minutes">Recordatorio en minutos</label>
                <input class="trebbia-input max-w-xs" id="reminder_minutes" name="reminder_minutes" type="number" min="0" max="40320" value="{{ old('reminder_minutes', $connection->reminder_minutes) }}" list="calendar-presets" placeholder="Sin recordatorio">
                <datalist id="calendar-presets">
                    @foreach ([1440, 720, 120, 60, 30, 15, 5] as $minutes)
                        <option value="{{ $minutes }}">
                    @endforeach
                </datalist>
                <button class="trebbia-button justify-self-start">Guardar recordatorio</button>
            </form>
        @else
            <form method="POST" action="{{ route('google-calendar.connect') }}">
                @csrf
                <button class="trebbia-button">{{ $connection?->status === 'reconnect' ? 'Reconectar Google Calendar' : 'Conectar Google Calendar' }}</button>
            </form>
        @endif
        @if ($connection && $connection->status !== 'disconnected')
            <form method="POST" action="{{ route('google-calendar.disconnect') }}" class="space-y-3">
                @csrf
                @method('DELETE')
                <p class="text-sm">Al desvincular, las citas que ya están en Google quedarán en ese calendario.</p>
                <button class="trebbia-button trebbia-button-secondary">Desvincular</button>
            </form>
        @endif
    </section>
@endsection
