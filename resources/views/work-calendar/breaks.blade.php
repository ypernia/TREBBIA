@extends('layouts.app')
@section('title', 'Disponibilidad | TREBBIA')
@section('page-title', 'Disponibilidad')
@section('content')
    @php($days = [1 => 'Lunes', 2 => 'Martes', 3 => 'Miércoles', 4 => 'Jueves', 5 => 'Viernes', 6 => 'Sábado', 7 => 'Domingo'])
    @include('partials.errors')
    <div class="mb-4 flex flex-wrap gap-2">
        <a class="trebbia-button trebbia-button-secondary" href="{{ route('work-calendar.index') }}">Mi calendario</a>
        @if ($manages)
            <a class="trebbia-button trebbia-button-secondary" href="{{ route('schedules.edit') }}">Horario general</a>
            <a class="trebbia-button trebbia-button-secondary" href="{{ route('profesionales.index') }}">Horarios de profesionales</a>
        @endif
    </div>
    @if ($preview)
        <section class="trebbia-card mb-4 space-y-3 p-4">
            <h2 class="font-bold">El descanso coincide con citas existentes</h2>
            <p>Al guardar, las citas se conservan. Puedes abrirlas para reprogramarlas.</p>
            @foreach ($preview['appointments'] as $appointment)
                <a class="block underline" href="{{ route('agenda.edit', $appointment['id']) }}">{{ $appointment['date'] }}</a>
            @endforeach
            <form method="POST" action="{{ $preview['id'] ? route('work-breaks.update', $preview['id']) : route('work-breaks.store') }}">
                @csrf
                @if ($preview['id']) @method('PUT') @endif
                <input type="hidden" name="confirm" value="{{ $preview['stamp'] }}">
                @foreach ($preview['data'] as $key => $value)
                    @foreach ((array) $value as $item)
                        <input type="hidden" name="{{ is_array($value) ? $key.'[]' : $key }}" value="{{ $item }}">
                    @endforeach
                @endforeach
                <button class="trebbia-button">Confirmar y conservar las citas</button>
            </form>
        </section>
    @endif
    @if ($profiles->isNotEmpty())
        <section class="trebbia-card mb-4 space-y-3 p-4">
            <h2 class="font-bold">Horarios de atención</h2>
            @foreach ($profiles as $profile)
                <details class="rounded-md border border-[#d7ddd7] p-3">
                    <summary>{{ $profile->name }}</summary>
                    <form method="POST" action="{{ route('work-breaks.schedule', $profile) }}" class="mt-3 space-y-3">
                        @csrf
                        @method('PUT')
                        @foreach ($days as $day => $label)
                            @php($row = $profile->schedules->firstWhere('weekday', $day))
                            <fieldset class="grid gap-2 sm:grid-cols-3">
                                <legend class="font-bold">{{ $label }}</legend>
                                <label>Jornada
                                    <select class="trebbia-input" name="schedule[{{ $day }}][mode]">
                                        <option value="inherit" @selected(!$row)>Horario del negocio</option>
                                        <option value="open" @selected($row && !$row->is_closed)>Horario propio</option>
                                        <option value="closed" @selected($row?->is_closed)>Cerrado</option>
                                    </select>
                                </label>
                                <label>Desde <input class="trebbia-input" name="schedule[{{ $day }}][starts_at]" type="time" value="{{ substr($row?->starts_at ?? '', 0, 5) }}"></label>
                                <label>Hasta <input class="trebbia-input" name="schedule[{{ $day }}][ends_at]" type="time" value="{{ substr($row?->ends_at ?? '', 0, 5) }}"></label>
                            </fieldset>
                        @endforeach
                        <button class="trebbia-button">Guardar horario</button>
                    </form>
                </details>
            @endforeach
        </section>
    @endif
    @if ($manages || $profiles->isNotEmpty())
        <section class="trebbia-card mb-4 p-4">
            <h2 class="mb-3 font-bold">Agregar descanso semanal</h2>
            <form method="POST" action="{{ route('work-breaks.store') }}" class="grid gap-3 md:grid-cols-2">
                @csrf
                @include('work-calendar.break-fields', ['values' => old(), 'editing' => false])
                <button class="trebbia-button justify-self-start">Guardar descanso</button>
            </form>
        </section>
    @endif
    <section class="trebbia-card space-y-3 p-4">
        <h2 class="font-bold">Descansos recurrentes</h2>
        @forelse ($breaks as $break)
            @php($canEdit = $manages || $profiles->contains('id', $break->professional_id))
            <details class="rounded-md border border-[#d7ddd7] p-3">
                <summary>{{ $days[$break->weekday] }} · {{ substr($break->starts_at, 0, 5) }}–{{ substr($break->ends_at, 0, 5) }} · {{ $break->label }} · {{ $break->professional?->name ?? 'Todo el negocio' }} · {{ $break->is_active ? 'Activo' : 'Inactivo' }}</summary>
                @if ($canEdit)
                    <form method="POST" action="{{ route('work-breaks.update', $break) }}" class="my-3 grid gap-3 md:grid-cols-2">
                        @csrf
                        @method('PUT')
                        @include('work-calendar.break-fields', ['values' => $break->toArray() + ['weekdays' => [$break->weekday]], 'editing' => true])
                        <button class="trebbia-button justify-self-start">Guardar cambios</button>
                    </form>
                    <details class="mb-3">
                        <summary>Copiar a otros días</summary>
                        <form method="POST" action="{{ route('work-breaks.update', $break) }}" class="my-2 grid gap-3 md:grid-cols-2">
                            @csrf
                            @method('PUT')
                            <input type="hidden" name="copy" value="1">
                            @foreach (['professional_id', 'label', 'starts_at', 'ends_at', 'is_active'] as $field)
                                <input type="hidden" name="{{ $field }}" value="{{ $field === 'is_active' ? (int) $break->is_active : $break->$field }}">
                            @endforeach
                            <div class="flex flex-wrap gap-3">
                                @foreach ($days as $day => $label)
                                    @if ($day !== $break->weekday)
                                        <label><input type="checkbox" name="weekdays[]" value="{{ $day }}"> {{ $label }}</label>
                                    @endif
                                @endforeach
                            </div>
                            <button class="trebbia-button trebbia-button-secondary justify-self-start">Copiar descanso</button>
                        </form>
                    </details>
                    <details>
                        <summary>Eliminar descanso</summary>
                        <form method="POST" action="{{ route('work-breaks.destroy', $break) }}">
                            @csrf
                            @method('DELETE')
                            <button class="trebbia-button trebbia-button-secondary">Confirmar eliminación</button>
                        </form>
                    </details>
                @endif
            </details>
        @empty
            <p>Aún no hay descansos configurados.</p>
        @endforelse
        {{ $breaks->links() }}
    </section>
@endsection
