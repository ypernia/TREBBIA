@extends('layouts.app')

@section('title', 'Respuesta a la reserva | TREBBIA')
@section('page-title', 'Respuesta a la reserva')

@section('content')
    <a href="{{ route('booking-notifications.index') }}" class="text-sm font-bold text-[#245f57] hover:underline">Volver a notificaciones</a>
    <section class="mt-4 max-w-2xl border-y border-[#e1e6e0] py-5">
        <h2 class="text-lg font-bold">{{ $notice->title() }}</h2>
        <dl class="mt-4 grid gap-3 text-sm sm:grid-cols-2">
            <div><dt class="font-bold">Solicitud</dt><dd>#{{ $notice->booking_request_id }}</dd></div>
            <div><dt class="font-bold">Cliente</dt><dd>{{ $notice->bookingRequest?->client?->name ?? 'Cliente' }}</dd></div>
            <div><dt class="font-bold">Servicio</dt><dd>{{ $notice->bookingRequest?->service?->name ?? 'Reserva' }}</dd></div>
            <div><dt class="font-bold">Horario propuesto</dt><dd>{{ $notice->proposed_at->setTimezone($business->timezone)->format('d/m/Y H:i') }}</dd></div>
            <div><dt class="font-bold">Fecha de respuesta</dt><dd>{{ $notice->created_at->copy()->setTimezone($business->timezone)->format('d/m/Y H:i') }}</dd></div>
        </dl>
        <div class="mt-5 flex flex-wrap gap-3">
            @if ($notice->bookingRequest?->appointment?->business_id === $business->id)
                <a href="{{ route('agenda.edit', $notice->bookingRequest->appointment) }}" class="trebbia-button">Ver cita</a>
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
