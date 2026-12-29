@extends('layouts.app')

@section('title', 'Agenda | TREBBIA')
@section('eyebrow', $business->name)
@section('page-title', 'Agenda')

@section('content')
    @if ($paymentHolds->isNotEmpty())
        <section class="trebbia-card mb-4 p-4" aria-label="Horarios esperando pago">
            <h2 class="font-bold">Horarios esperando pago</h2>
            @foreach ($paymentHolds as $hold)
                <p class="mt-1 text-sm">
                    {{ \App\Support\BookingTime::fromInstant($hold->booking['starts_at'], $business->timezone)->format('d/m H:i') }}
                    · Orden #{{ $hold->booking_payment_order_id }}
                    · Vence {{ $hold->expires_at->setTimezone($business->timezone)->format('d/m H:i') }}
                </p>
            @endforeach
            <a class="mt-2 inline-block font-semibold text-[#245f57]" href="{{ route('booking-payments.index') }}">Ver recaudos</a>
        </section>
    @endif
    @if (session('date_filter_warning'))
        <p role="status" class="mb-4 text-sm">{{ session('date_filter_warning') }}</p>
    @endif
    @php
        $statusStyles = [
            'scheduled' => 'bg-[#eef2ff] text-[#39447a]',
            'confirmed' => 'bg-[#edf7f4] text-[#245f57]',
            'cancelled' => 'bg-[#fff4f2] text-[#8a3027]',
            'completed' => 'bg-[#f1f1ef] text-[#53615d]',
        ];
        $sourceStyles = [
            'internal' => 'bg-[#f1f5f9] text-[#334155]',
            'public_booking' => 'bg-[#ecfeff] text-[#155e75]',
            'whatsapp' => 'bg-[#edf7f4] text-[#245f57]',
        ];
    @endphp

    <section class="trebbia-card mb-5 overflow-hidden border {{ $agendaStatus['attention_count'] > 0 ? 'border-[#f4c7b8] bg-[#fff7ed]' : 'border-[#b9dfd5] bg-[#edf8f5]' }}">
        <div class="grid gap-4 p-5 lg:grid-cols-[1fr_auto] lg:items-center">
            <div>
                <p class="text-sm font-bold uppercase tracking-[0.16em] text-[#64716d]">Centro de atencion</p>
                <h2 class="mt-1 text-2xl font-bold">{{ $agendaStatus['title'] }}</h2>
                <p class="mt-1 text-sm leading-6 text-[#64716d]">{{ $agendaStatus['message'] }}</p>
            </div>
            <div class="grid grid-cols-2 gap-3 text-center sm:min-w-[30rem] lg:grid-cols-5">
                <div class="rounded-md bg-white/70 p-3">
                    <p class="text-2xl font-bold">{{ $appointments->count() }}</p>
                    <p class="text-xs font-bold uppercase tracking-[0.12em] text-[#64716d]">Citas</p>
                </div>
                <div class="rounded-md bg-white/70 p-3">
                    <p class="text-2xl font-bold">{{ $pendingBookingRequests->count() }}</p>
                    <p class="text-xs font-bold uppercase tracking-[0.12em] text-[#64716d]">Solicitudes</p>
                </div>
                <div class="rounded-md bg-white/70 p-3">
                    <p class="text-2xl font-bold">{{ $agendaStatus['pending_appointments'] }}</p>
                    <p class="text-xs font-bold uppercase tracking-[0.12em] text-[#64716d]">Pendientes</p>
                </div>
                <div class="rounded-md bg-white/70 p-3">
                    <p class="text-2xl font-bold">{{ $agendaStatus['contact_follow_ups'] }}</p>
                    <p class="text-xs font-bold uppercase tracking-[0.12em] text-[#64716d]">Contactar</p>
                </div>
                <div class="rounded-md bg-white/70 p-3">
                    <p class="text-2xl font-bold">{{ $agendaStatus['upcoming_blocks'] }}</p>
                    <p class="text-xs font-bold uppercase tracking-[0.12em] text-[#64716d]">Bloqueos</p>
                </div>
            </div>
        </div>
    </section>

    <div class="mb-5 flex flex-col gap-3 xl:flex-row xl:items-end xl:justify-between">
        <form method="GET" action="{{ route('agenda.index') }}" class="trebbia-card grid gap-3 p-4 md:grid-cols-[9rem_10rem_1fr_1fr_10rem_auto] md:items-end">
            <div>
                <label class="trebbia-label" for="view">Vista</label>
                <select class="trebbia-input" id="view" name="view">
                    <option value="day" @selected($view === 'day')>Dia</option>
                    <option value="week" @selected($view === 'week')>Semana</option>
                </select>
            </div>
            <div>
                <label class="trebbia-label" for="date">Fecha</label>
                <input class="trebbia-input" id="date" type="date" name="date" value="{{ $date->format('Y-m-d') }}">
            </div>
            <div>
                <label class="trebbia-label" for="professional_id">Profesional</label>
                <select class="trebbia-input" id="professional_id" name="professional_id">
                    <option value="">Todos</option>
                    @foreach ($professionals as $professional)
                        <option value="{{ $professional->id }}" @selected((string) $filters['professional_id'] === (string) $professional->id)>{{ $professional->name }}</option>
                    @endforeach
                </select>
            </div>
            <div>
                <label class="trebbia-label" for="service_id">Servicio</label>
                <select class="trebbia-input" id="service_id" name="service_id">
                    <option value="">Todos</option>
                    @foreach ($services as $service)
                        <option value="{{ $service->id }}" @selected((string) $filters['service_id'] === (string) $service->id)>{{ $service->name }}</option>
                    @endforeach
                </select>
            </div>
            <div>
                <label class="trebbia-label" for="status">Estado</label>
                <select class="trebbia-input" id="status" name="status">
                    <option value="">Todos</option>
                    @foreach ($statuses as $value => $label)
                        <option value="{{ $value }}" @selected($filters['status'] === $value)>{{ $label }}</option>
                    @endforeach
                </select>
            </div>
            <button class="trebbia-button trebbia-button-secondary">Filtrar</button>
        </form>
        <div class="flex flex-col gap-2 sm:flex-row">
            <a class="trebbia-button trebbia-button-secondary" href="{{ route('blocked-times.create', ['date' => $date->format('Y-m-d')]) }}">Bloquear horario</a>
            <a class="trebbia-button" href="{{ route('agenda.create', ['date' => $date->format('Y-m-d')]) }}">Nueva cita</a>
        </div>
    </div>

    <div class="mb-5 flex flex-wrap gap-2">
        <a class="rounded-md border border-[#d7ddd7] bg-white px-3 py-2 text-sm font-bold text-[#245f57]" href="{{ route('agenda.index', ['view' => $view, 'date' => $date->subDay()->format('Y-m-d')] + array_filter($filters)) }}">Anterior</a>
        <a class="rounded-md border border-[#d7ddd7] bg-white px-3 py-2 text-sm font-bold text-[#245f57]" href="{{ route('agenda.index', ['view' => $view, 'date' => today($business->timezone)->format('Y-m-d')] + array_filter($filters)) }}">Hoy</a>
        <a class="rounded-md border border-[#d7ddd7] bg-white px-3 py-2 text-sm font-bold text-[#245f57]" href="{{ route('agenda.index', ['view' => $view, 'date' => $date->addDay()->format('Y-m-d')] + array_filter($filters)) }}">Siguiente</a>
    </div>

    <div class="grid gap-6 xl:grid-cols-[1fr_24rem]">
        <section class="trebbia-card overflow-hidden">
            @if ($errors->has('booking_request'))
                <div class="border-b border-[#f0c9c4] bg-[#fff4f2] px-5 py-4 text-sm font-semibold text-[#8a3027]">
                    {{ $errors->first('booking_request') }}
                    @if (session('booking_request_alternatives'))
                        <p class="mt-2 text-[#53615d]">
                            Opciones disponibles:
                            {{ implode(' / ', session('booking_request_alternatives')) }}
                        </p>
                    @endif
                </div>
            @endif

            <div class="border-b border-[#e7ebe7] p-5">
                <h2 class="text-lg font-bold">{{ $view === 'week' ? 'Semana del '.$weekStart->format('d/m/Y') : $date->isoFormat('dddd DD/MM/YYYY') }}</h2>
                <p class="mt-1 text-sm text-[#64716d]">{{ $appointments->count() }} cita{{ $appointments->count() === 1 ? '' : 's' }} en la vista actual.</p>
            </div>

            @if ($view === 'week')
                <div class="grid divide-y divide-[#e7ebe7] lg:grid-cols-7 lg:divide-x lg:divide-y-0">
                    @foreach ($weekDays as $day)
                        @php $dayAppointments = $appointmentsByDay->get($day->toDateString(), collect()); @endphp
                        <div class="min-h-48 p-4">
                            <div class="flex items-start justify-between gap-3">
                                <div>
                                    <p class="text-sm font-bold text-[#245f57]">{{ $day->isoFormat('ddd') }}</p>
                                    <p class="text-xl font-bold">{{ $day->format('d') }}</p>
                                </div>
                                <a class="rounded-md border border-[#d7ddd7] px-2 py-1 text-xs font-bold text-[#245f57]" href="{{ route('agenda.create', ['date' => $day->format('Y-m-d'), 'professional_id' => $filters['professional_id'], 'service_id' => $filters['service_id']]) }}">Crear</a>
                            </div>
                            <div class="mt-4 space-y-2">
                                @forelse ($dayAppointments as $appointment)
                                    <a href="{{ route('agenda.edit', $appointment) }}" class="block rounded-md border border-[#e1e6e0] bg-white p-3 hover:border-[#b9d8cd]">
                                        <p class="text-sm font-bold">{{ $appointment->starts_at->format('H:i') }} - {{ $appointment->ends_at->format('H:i') }}</p>
                                        <p class="mt-1 text-sm text-[#53615d]">{{ $appointment->service?->name ?: 'Servicio' }}</p>
                                        <p class="text-xs text-[#64716d]">{{ $appointment->professional?->name ?: 'Profesional' }}</p>
                                        <p class="text-xs text-[#64716d]">{{ $appointment->client?->name ?: 'Cliente sin asignar' }}</p>
                                        <span class="mt-2 inline-flex w-fit rounded-md px-2 py-1 text-[11px] font-bold {{ $sourceStyles[$appointment->source_channel] ?? 'bg-[#f1f1ef] text-[#53615d]' }}">{{ $appointment->sourceLabel() }}</span>
                                    </a>
                                @empty
                                    <p class="rounded-md border border-dashed border-[#cfd8d2] p-3 text-sm text-[#64716d]">Sin citas</p>
                                @endforelse
                            </div>
                        </div>
                    @endforeach
                </div>
            @else
                @forelse ($appointments as $appointment)
                    <div class="grid gap-3 border-b border-[#e7ebe7] p-5 md:grid-cols-[7rem_1fr_9rem_10rem] md:items-center">
                        <div>
                            <p class="text-xl font-bold">{{ $appointment->starts_at->format('H:i') }}</p>
                            <p class="text-sm text-[#64716d]">{{ $appointment->ends_at->format('H:i') }}</p>
                        </div>
                        <div>
                            <p class="font-bold">{{ $appointment->service?->name ?: 'Servicio sin asignar' }}</p>
                            <p class="mt-1 text-sm text-[#64716d]">
                                @if ($appointment->client)
                                    <a class="font-semibold text-[#245f57] hover:underline" href="{{ route('clientes.show', $appointment->client) }}">{{ $appointment->client->name }}</a>
                                @else
                                    Cliente sin asignar
                                @endif
                                - {{ $appointment->professional?->name ?: 'Profesional sin asignar' }}
                            </p>
                            @if ($appointment->resource)
                                <p class="mt-1 text-sm text-[#64716d]">Recurso: {{ $appointment->resource->name }}</p>
                            @endif
                            @if ($appointment->contactStatusLabel())
                                <span class="mt-2 inline-flex w-fit rounded-md bg-[#fff7ed] px-2 py-1 text-xs font-bold text-[#8a3027]">{{ $appointment->contactStatusLabel() }}</span>
                            @endif
                        </div>
                        <span class="w-fit rounded-md px-2 py-1 text-xs font-bold {{ $statusStyles[$appointment->status] ?? 'bg-[#f1f1ef] text-[#53615d]' }}">{{ $statuses[$appointment->status] ?? ucfirst($appointment->status) }}</span>
                        <div class="flex items-center gap-2 md:justify-end">
                            <span class="hidden rounded-md px-2 py-1 text-xs font-bold md:inline-flex {{ $sourceStyles[$appointment->source_channel] ?? 'bg-[#f1f1ef] text-[#53615d]' }}">{{ $appointment->sourceLabel() }}</span>
                            <a class="trebbia-icon-button" href="{{ route('agenda.edit', $appointment) }}" title="Editar cita" aria-label="Editar cita de {{ $appointment->client?->name ?: 'cliente sin asignar' }}">
                                <x-icon name="edit" class="size-4" />
                            </a>
                            <form method="POST" action="{{ route('agenda.destroy', $appointment) }}" onsubmit="return confirm('Archivar esta cita?');">
                                @csrf
                                @method('DELETE')
                                <button class="trebbia-icon-button trebbia-icon-button-danger" title="Archivar cita" aria-label="Archivar cita">
                                    <x-icon name="archive" class="size-4" />
                                </button>
                            </form>
                        </div>
                    </div>
                @empty
                    <x-empty-state
                        icon="calendar"
                        title="No hay citas en este dia"
                        body="Crea una cita manual o comparte tu enlace para empezar a recibir reservas."
                        :action="route('agenda.create', ['date' => $date->format('Y-m-d')])"
                        action-label="Crear cita"
                    />
                @endforelse
            @endif
        </section>

        <aside class="space-y-6">
            <section class="trebbia-card p-5">
                <h2 class="text-lg font-bold">Solicitudes pendientes</h2>
                <div class="mt-4 space-y-3">
                    @forelse ($pendingBookingRequests as $bookingRequest)
                        @php
                            $availability = $pendingBookingRequestAlternatives[$bookingRequest->id] ?? null;
                            $proposal = $bookingRequest->source_metadata['alternative_proposal'] ?? null;
                        @endphp
                        <div class="rounded-md border {{ $availability && ! $availability['is_available'] ? 'border-[#f4c7b8] bg-[#fffaf7]' : 'border-[#e1e6e0]' }} p-4">
                            <p class="font-bold">{{ $bookingRequest->starts_at->format('d/m H:i') }}</p>
                            <p class="mt-1 text-sm text-[#64716d]">{{ $bookingRequest->client?->name ?: 'Cliente sin asignar' }}</p>
                            <p class="text-sm text-[#64716d]">{{ $bookingRequest->service?->name }} / {{ $bookingRequest->professional?->name }}</p>

                            @if ($proposal)
                                <div class="mt-3 rounded-md border border-[#b9dfd5] bg-[#edf8f5] p-3 text-sm text-[#245f57]">
                                    <p class="font-bold">{{ $proposal['status'] === 'expired' ? 'Horario propuesto vencido' : 'Horario alternativo propuesto' }}</p>
                                    <p class="mt-1">{{ \Carbon\CarbonImmutable::parse($proposal['proposed_starts_at'])->setTimezone($business->timezone)->format('d/m H:i') }}</p>
                                </div>
                            @endif

                            @if ($availability && ! $availability['is_available'])
                                <div class="mt-3 rounded-md border border-[#f0c9c4] bg-white p-3 text-sm">
                                    <p class="font-bold text-[#8a3027]">El horario solicitado ya no esta disponible.</p>
                                    <p class="mt-1 text-[#64716d]">Horarios que si funcionan:</p>

                                    @if ($availability['same_professional']->isNotEmpty())
                                        <div class="mt-3 space-y-2">
                                            <p class="text-xs font-bold uppercase tracking-[0.12em] text-[#64716d]">Mismo profesional</p>
                                            @foreach ($availability['same_professional']->take(3) as $slot)
                                                <form method="POST" action="{{ route('booking-requests.propose', $bookingRequest) }}">
                                                    @csrf
                                                    @method('PATCH')
                                                    <input type="hidden" name="date" value="{{ $slot['starts_at']->format('Y-m-d') }}">
                                                    <input type="hidden" name="starts_at" value="{{ $slot['starts_at']->format('H:i') }}">
                                                    <input type="hidden" name="professional_id" value="{{ $slot['professional_id'] }}">
                                                    <button class="w-full rounded-md border border-[#d7ddd7] bg-[#f6faf8] px-3 py-2 text-left font-bold text-[#245f57] hover:border-[#9ec8bc]">
                                                        Proponer {{ $slot['starts_at']->format('d/m H:i') }}
                                                    </button>
                                                </form>
                                            @endforeach
                                        </div>
                                    @endif

                                    @if ($availability['other_professionals']->isNotEmpty())
                                        <div class="mt-3 space-y-2">
                                            <p class="text-xs font-bold uppercase tracking-[0.12em] text-[#64716d]">Tambien disponible con otro profesional</p>
                                            @foreach ($availability['other_professionals']->take(3) as $slot)
                                                <form method="POST" action="{{ route('booking-requests.propose', $bookingRequest) }}">
                                                    @csrf
                                                    @method('PATCH')
                                                    <input type="hidden" name="date" value="{{ $slot['starts_at']->format('Y-m-d') }}">
                                                    <input type="hidden" name="starts_at" value="{{ $slot['starts_at']->format('H:i') }}">
                                                    <input type="hidden" name="professional_id" value="{{ $slot['professional_id'] }}">
                                                    <button class="w-full rounded-md border border-[#d7ddd7] bg-white px-3 py-2 text-left font-bold text-[#245f57] hover:border-[#9ec8bc]">
                                                        {{ $slot['starts_at']->format('d/m H:i') }} - {{ $slot['professional_name'] }}
                                                    </button>
                                                </form>
                                            @endforeach
                                        </div>
                                    @endif

                                    @if ($availability['same_professional']->isEmpty() && $availability['other_professionals']->isEmpty())
                                        <p class="mt-3 rounded-md border border-dashed border-[#cfd8d2] p-3 text-[#64716d]">No encontramos alternativas cercanas con las reglas actuales.</p>
                                    @endif
                                </div>
                            @endif

                            <div class="mt-3 grid gap-2 sm:grid-cols-2 xl:grid-cols-1">
                                <form method="POST" action="{{ route('booking-requests.accept', $bookingRequest) }}">
                                    @csrf
                                    @method('PATCH')
                                    <button class="trebbia-button w-full">Aceptar</button>
                                </form>
                                <form method="POST" action="{{ route('booking-requests.reject', $bookingRequest) }}">
                                    @csrf
                                    @method('PATCH')
                                    <button class="trebbia-button trebbia-button-secondary w-full">Rechazar</button>
                                </form>
                            </div>
                        </div>
                    @empty
                        <p class="rounded-md border border-dashed border-[#cfd8d2] p-4 text-sm text-[#64716d]">Sin solicitudes por aprobar.</p>
                    @endforelse
                </div>
            </section>

            <section class="trebbia-card p-5">
                <h2 class="text-lg font-bold">Seguimiento de contacto</h2>
                <div class="mt-4 space-y-3">
                    @forelse ($contactFollowUpAppointments as $appointment)
                        <a href="{{ route('agenda.edit', $appointment) }}" class="block rounded-md border border-[#e1e6e0] p-4 hover:border-[#b9d8cd]">
                            <p class="font-bold">{{ $appointment->starts_at->format('d/m H:i') }}</p>
                            <p class="mt-1 text-sm text-[#64716d]">{{ $appointment->client?->name ?: 'Cliente sin asignar' }}</p>
                            <p class="text-sm text-[#64716d]">{{ $appointment->service?->name }} / {{ $appointment->professional?->name }}</p>
                            <span class="mt-3 inline-flex rounded-md bg-[#fff7ed] px-2 py-1 text-xs font-bold text-[#8a3027]">{{ $appointment->contactStatusLabel() }}</span>
                        </a>
                    @empty
                        <p class="rounded-md border border-dashed border-[#cfd8d2] p-4 text-sm text-[#64716d]">Sin citas pendientes por contactar.</p>
                    @endforelse
                </div>
            </section>

            <section class="trebbia-card p-5">
                <h2 class="text-lg font-bold">Bloqueos proximos</h2>
                <div class="mt-4 space-y-3">
                    @forelse ($upcomingBlockedTimes as $blockedTime)
                        <div class="rounded-md border border-[#e1e6e0] p-4">
                            <p class="font-bold">{{ $blockedTime->starts_at->format('d/m H:i') }} - {{ $blockedTime->ends_at->format('H:i') }}</p>
                            <p class="mt-1 text-sm text-[#64716d]">{{ $blockedTime->reason ?: 'Bloqueo de agenda' }}</p>
                            <p class="text-sm text-[#64716d]">
                                @if ($blockedTime->professional)
                                    Profesional: {{ $blockedTime->professional->name }}
                                @elseif ($blockedTime->resource)
                                    Recurso: {{ $blockedTime->resource->name }}
                                @else
                                    Agenda general
                                @endif
                            </p>
                            <a class="mt-3 inline-flex text-sm font-bold text-[#245f57] hover:underline" href="{{ route('blocked-times.show', $blockedTime) }}">Resolver citas</a>
                        </div>
                    @empty
                        <p class="rounded-md border border-dashed border-[#cfd8d2] p-4 text-sm text-[#64716d]">Sin bloqueos proximos.</p>
                    @endforelse
                </div>
            </section>

            <section class="trebbia-card p-5">
                <h2 class="text-lg font-bold">Proximas citas</h2>
                <div class="mt-4 space-y-3">
                    @forelse ($upcoming as $appointment)
                        <a href="{{ route('agenda.edit', $appointment) }}" class="block rounded-md border border-[#e1e6e0] p-4 hover:border-[#b9d8cd]">
                            <p class="font-bold">{{ $appointment->starts_at->format('d/m H:i') }}</p>
                            <p class="mt-1 text-sm text-[#64716d]">{{ $appointment->client?->name ?: 'Cliente sin asignar' }}</p>
                            <p class="text-sm text-[#64716d]">{{ $appointment->service?->name }}</p>
                            <span class="mt-3 inline-flex rounded-md px-2 py-1 text-xs font-bold {{ $sourceStyles[$appointment->source_channel] ?? 'bg-[#f1f1ef] text-[#53615d]' }}">{{ $appointment->sourceLabel() }}</span>
                        </a>
                    @empty
                        <p class="rounded-md border border-dashed border-[#cfd8d2] p-4 text-sm text-[#64716d]">Sin proximas citas.</p>
                    @endforelse
                </div>
            </section>
        </aside>
    </div>
@endsection
