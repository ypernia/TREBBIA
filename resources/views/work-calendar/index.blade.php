@extends('layouts.app')
@section('title', 'Mi calendario | TREBBIA')
@section('page-title', 'Mi calendario')
@section('content')
    @include('partials.errors')
    @php($filters = request()->only(['view', 'professional_id', 'service_id', 'branch_id', 'status', 'cancelled']))
    <div class="mb-4 flex flex-wrap gap-2">
        <a class="trebbia-button trebbia-button-secondary" href="{{ route('work-calendar.index', $filters + ['date' => $previous->toDateString()]) }}">Anterior</a>
        <a class="trebbia-button trebbia-button-secondary" href="{{ route('work-calendar.index', $filters + ['date' => $today->toDateString()]) }}">Hoy</a>
        <a class="trebbia-button trebbia-button-secondary" href="{{ route('work-calendar.index', $filters + ['date' => $next->toDateString()]) }}">Siguiente</a>
        @if ($manages || $profiles->count() === 1)
            <a class="trebbia-button" href="{{ route('blocked-times.create', array_filter(['date' => $date->toDateString(), 'scope' => $profile ? 'professional' : null, 'professional_id' => $profile?->id])) }}">Bloquear horario</a>
        @endif
        <a class="trebbia-button trebbia-button-secondary" href="{{ route('work-breaks.index') }}">Disponibilidad</a>
        @if (auth()->check() && $business->professionals()->where('user_id', auth()->id())->where('is_active', true)->count() === 1)
            <a class="trebbia-button trebbia-button-secondary" href="{{ route('google-calendar.show') }}">Calendarios externos</a>
        @endif
    </div>
    <form method="GET" class="trebbia-card mb-4 grid gap-3 p-4 sm:grid-cols-2 xl:grid-cols-3">
        <label>Vista <select class="trebbia-input" name="view">
            @foreach (['day' => 'Día', 'week' => 'Semana', 'month' => 'Mes'] as $value => $label)
                <option value="{{ $value }}" @selected($view === $value)>{{ $label }}</option>
            @endforeach
        </select></label>
        <label>Fecha <input class="trebbia-input" name="date" type="date" value="{{ $date->toDateString() }}" required></label>
        <label>Profesional <select class="trebbia-input" name="professional_id">
            <option value="">Todos los autorizados</option>
            @foreach ($profiles as $item)<option value="{{ $item->id }}" @selected($profile?->id === $item->id)>{{ $item->name }}</option>@endforeach
        </select></label>
        <label>Servicio <select class="trebbia-input" name="service_id">
            <option value="">Todos</option>
            @foreach ($services as $item)<option value="{{ $item->id }}" @selected($service?->id === $item->id)>{{ $item->name }}</option>@endforeach
        </select></label>
        <label>Sede <select class="trebbia-input" name="branch_id">
            <option value="">Todas</option>
            @foreach ($branches as $item)<option value="{{ $item->id }}" @selected($branch?->id === $item->id)>{{ $item->name }}</option>@endforeach
        </select></label>
        <label>Estado <select class="trebbia-input" name="status">
            <option value="">Todos</option>
            @foreach ($labels as $type => [$label])<option value="{{ $type }}" @selected($status === $type)>{{ $label }}</option>@endforeach
        </select></label>
        <label><input name="cancelled" value="1" type="checkbox" @checked($showCancelled)> Mostrar canceladas</label>
        <button class="trebbia-button justify-self-start">Aplicar filtros</button>
    </form>
    <section class="trebbia-card mb-4 p-4">
        <h2 class="mb-2 font-bold">Resumen del {{ $date->format('d/m/Y') }}</h2>
        <p class="mb-2 text-sm">La ocupación considera toda la jornada de los profesionales seleccionados.</p>
        <dl class="grid grid-cols-2 gap-3 md:grid-cols-3 xl:grid-cols-6">
            @foreach ($summary as $label => $value)<div><dt class="text-sm">{{ $label }}</dt><dd class="text-xl font-bold">{{ $value }}</dd></div>@endforeach
        </dl>
    </section>
    @if ($view === 'day')
        <section class="trebbia-card mb-4 p-4">
            <h2 class="mb-2 font-bold">Horarios disponibles</h2>
            @if ($profile && $service)
                <div class="flex flex-wrap gap-2">
                    @forelse ($slots as $slot)
                        <a class="trebbia-button trebbia-button-secondary" href="{{ route('agenda.create', array_filter(['date' => $date->toDateString(), 'starts_at' => $slot->format('H:i'), 'service_id' => $service->id, 'professional_id' => $profile->id, 'branch_id' => $branch?->id])) }}">{{ $slot->format('H:i') }}</a>
                    @empty
                        <p>No hay espacios para el servicio y profesional seleccionados.</p>
                    @endforelse
                </div>
            @else
                <p>Selecciona un profesional y un servicio para ver los horarios disponibles.</p>
            @endif
        </section>
    @endif
    <div class="grid gap-3 {{ $view === 'day' ? '' : 'md:grid-cols-2 xl:grid-cols-3' }}">
        @foreach ($days as $key => $events)
            <section class="trebbia-card min-w-0 space-y-2 p-4">
                <h2 class="font-bold"><a href="{{ route('work-calendar.index', ['view' => 'day', 'date' => $key] + $filters) }}">{{ \Carbon\CarbonImmutable::parse($key)->format('d/m/Y') }}</a></h2>
                @forelse ($events as $event)
                    @php([$label, $color, $icon] = $labels[$event['type']] ?? ['Cita', 'bg-gray-100', 'calendar'])
                    <article class="rounded-md p-2 {{ $color }}">
                        <div class="flex items-center gap-2 text-sm font-bold"><x-icon :name="$icon" class="h-4 w-4" />{{ $event['time'] }} · {{ $label }}</div>
                        <p class="break-words">{{ $event['title'] }} {{ $event['detail'] ? '· '.$event['detail'] : '' }}</p>
                        @if (($event['model'] ?? null) instanceof \App\Models\Appointment)
                            <a class="text-sm underline" href="{{ route('agenda.edit', $event['model']) }}">Abrir cita</a>
                            @if ($event['model']->client)<a class="ml-2 text-sm underline" href="{{ route('clientes.show', $event['model']->client) }}">Ficha del cliente</a>@endif
                        @elseif (($event['model'] ?? null) instanceof \App\Models\BookingRequest)
                            <div class="flex flex-wrap gap-2">
                                @foreach (['accept' => 'Aceptar', 'reject' => 'Rechazar'] as $action => $text)
                                    <form method="POST" action="{{ route('booking-requests.'.$action, $event['model']) }}">
                                        @csrf
                                        @method('PATCH')
                                        <button class="trebbia-button trebbia-button-secondary">{{ $text }}</button>
                                    </form>
                                @endforeach
                            </div>
                        @endif
                    </article>
                @empty
                    <p class="text-sm">Sin movimientos para este día.</p>
                @endforelse
            </section>
        @endforeach
    </div>
@endsection
