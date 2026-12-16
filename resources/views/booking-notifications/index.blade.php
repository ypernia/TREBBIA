@extends('layouts.app')

@section('title', 'Notificaciones | TREBBIA')
@section('page-title', 'Notificaciones')

@section('content')
    <div class="mb-5 flex flex-wrap items-end justify-between gap-4">
        <form method="GET" action="{{ route('booking-notifications.index') }}" class="flex flex-wrap items-end gap-3">
            <label class="text-sm font-semibold">Movimiento
                <select name="type" class="trebbia-input mt-1">
                    <option value="">Todas</option>
                    @foreach (\App\Models\BookingNotification::LABELS as $type => $label)
                        <option value="{{ $type }}" @selected(($filters['type'] ?? '') === $type)>{{ $label }}</option>
                    @endforeach
                </select>
            </label>
            <label class="text-sm font-semibold">Fecha del movimiento
                <input type="date" name="date" value="{{ $filters['date'] ?? '' }}" class="trebbia-input mt-1">
            </label>
            <button class="trebbia-button trebbia-button-secondary">Filtrar</button>
            @if (filled($filters['date'] ?? null) || filled($filters['type'] ?? null))
                <a href="{{ route('booking-notifications.index') }}" class="self-center text-sm font-bold text-[#245f57]">Limpiar</a>
            @endif
        </form>
        @if ($hasUnread)
            <form method="POST" action="{{ route('booking-notifications.read-all') }}">
                @csrf
                @method('PATCH')
                <button class="trebbia-button trebbia-button-secondary">Marcar todo como le&iacute;do</button>
            </form>
        @endif
    </div>

    <ul class="overflow-hidden rounded-lg border border-[#e1e6e0] bg-white divide-y divide-[#e1e6e0]">
        @forelse ($notifications as $notice)
            @php($reservation = $notice->reservation())
            <li class="flex flex-wrap items-start justify-between gap-3 px-4 py-4 {{ $notice->read_at ? '' : 'bg-[#edf7f4]' }}">
                <div class="min-w-0 wrap-anywhere">
                    <a href="{{ route('booking-notifications.show', $notice) }}" class="font-bold text-[#245f57] hover:underline">{{ $notice->title() }}</a>
                    @unless ($notice->read_at)
                        <span class="ml-2 text-xs font-semibold text-[#245f57]">Sin leer</span>
                    @endunless
                    <p class="mt-1 text-sm">{{ $reservation?->client?->name ?? 'Cliente' }} &middot; {{ $reservation?->service?->name ?? 'Reserva' }}</p>
                    <p class="mt-1 text-sm text-[#53615d]">Horario: {{ $notice->proposed_at->setTimezone($business->timezone)->format('d/m/Y H:i') }}</p>
                    <p class="mt-1 text-xs text-[#53615d]">Registrado el {{ $notice->created_at->copy()->setTimezone($business->timezone)->format('d/m/Y H:i') }}</p>
                </div>
                @unless ($notice->read_at)
                    <form method="POST" action="{{ route('booking-notifications.read', $notice) }}">
                        @csrf
                        @method('PATCH')
                        <button class="trebbia-button trebbia-button-secondary">Marcar como le&iacute;da</button>
                    </form>
                @endunless
            </li>
        @empty
            <li class="px-4 py-8 text-center text-sm text-[#53615d]">No hay notificaciones para mostrar.</li>
        @endforelse
    </ul>
    <div class="mt-5">{{ $notifications->links() }}</div>
@endsection
