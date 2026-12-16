@extends('layouts.app')

@section('title', 'Detalle de notificación | TREBBIA')
@section('page-title', 'Detalle de notificación')

@section('content')
    @php
        $reservation = $notice->reservation();
        $appointment = $notice->appointment ?? $notice->bookingRequest?->appointment;
    @endphp
    <a href="{{ route('booking-notifications.index') }}" class="text-sm font-bold text-[#245f57] hover:underline">Volver a notificaciones</a>
    <section class="mt-4 max-w-2xl border-y border-[#e1e6e0] py-5">
        <h2 class="text-lg font-bold">{{ $notice->title() }}</h2>
        <dl class="mt-4 grid gap-3 text-sm sm:grid-cols-2">
            <div><dt class="font-bold">{{ $notice->booking_request_id ? 'Solicitud' : 'Cita' }}</dt><dd>#{{ $notice->booking_request_id ?? $notice->appointment_id }}</dd></div>
            <div><dt class="font-bold">Cliente</dt><dd>{{ $reservation?->client?->name ?? 'Cliente' }}</dd></div>
            <div><dt class="font-bold">Servicio</dt><dd>{{ $reservation?->service?->name ?? 'Reserva' }}</dd></div>
            <div><dt class="font-bold">Horario</dt><dd>{{ $notice->proposed_at->setTimezone($business->timezone)->format('d/m/Y H:i') }}</dd></div>
            <div><dt class="font-bold">Fecha del movimiento</dt><dd>{{ $notice->created_at->copy()->setTimezone($business->timezone)->format('d/m/Y H:i') }}</dd></div>
        </dl>
        <div class="mt-5 flex flex-wrap gap-3">
            @if ($appointment?->business_id === $business->id && ! $appointment->trashed())
                <a href="{{ route('agenda.edit', $appointment) }}" class="trebbia-button">Ver cita</a>
            @elseif ($notice->bookingRequest?->status === \App\Models\BookingRequest::STATUS_PENDING)
                <a href="{{ route('agenda.index') }}" class="trebbia-button">Ver agenda</a>
            @endif
            @unless ($notice->read_at)
                <form method="POST" action="{{ route('booking-notifications.read', $notice) }}">
                    @csrf
                    @method('PATCH')
                    <button class="trebbia-button trebbia-button-secondary">Marcar como le&iacute;da</button>
                </form>
            @endunless
        </div>
    </section>
@endsection
