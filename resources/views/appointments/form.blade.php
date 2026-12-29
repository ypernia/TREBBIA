@extends('layouts.app')

@section('title', ($appointment->exists ? 'Editar cita' : 'Nueva cita').' | TREBBIA')
@section('eyebrow', $business->name)
@section('page-title', $appointment->exists ? 'Editar cita' : 'Nueva cita')

@section('content')
    @php
        $selectedDate = old('date', request('date', $appointment->exists ? $appointment->starts_at->format('Y-m-d') : today($business->timezone)->format('Y-m-d')));
        $selectedTime = substr((string) old('starts_at', request('starts_at', $appointment->exists ? $appointment->starts_at->format('H:i') : '09:00')), 0, 5);
        $selectedClient = old('client_id', request('client_id', $appointment->client_id));
        $selectedService = old('service_id', request('service_id', $appointment->service_id));
        $selectedProfessional = old('professional_id', request('professional_id', $appointment->professional_id));
        $selectedResource = old('resource_id', request('resource_id', $appointment->resource_id));
        $selectedBranch = old('branch_id', request('branch_id', $appointment->branch_id));
        $selectedStatus = old('status', request('status', $appointment->status ?: 'scheduled'));
    @endphp

    @if ($appointment->exists && in_array($business->pivot?->role, ['owner', 'admin'], true))
        @php($payment = $appointment->paymentOrder()->where('business_id', $business->id)->with(['appointment', 'movements'])->first())
        @if ($payment)
            <aside class="trebbia-card mb-4 max-w-4xl p-4">
                <strong>{{ $payment->statusLabel() }}</strong>
                @if ($payment->balanceMinor() !== null)
                    <span> · Saldo COP {{ number_format($payment->balanceMinor() / 100, 2, ',', '.') }}</span>
                @endif
                <a href="{{ route('booking-payments.index') }}" class="ml-2 font-semibold text-[#245f57]">Ver recaudos</a>
            </aside>
        @endif
    @endif

    @if ($appointment->exists && $appointment->client_id && $appointment->status !== \App\Models\Appointment::STATUS_CANCELLED
        && \App\Support\ModuleAvailability::clinicalHistory($business)
        && app(\App\Support\ClinicalAccess::class)->professional($business, auth()->user())?->id === $appointment->professional_id)
        <a class="trebbia-button mb-4" href="{{ route('clinical-records.create', ['appointment_id' => $appointment->id]) }}">Iniciar atención</a>
    @endif

    <div class="trebbia-card max-w-4xl p-6">
        @include('partials.errors')
        @if ($errors->has('plan'))
            <a class="mt-2 inline-block font-bold underline" href="{{ route('membership.index') }}">Ver membresía</a>
        @endif

        @if ($clients->isEmpty() || $professionals->isEmpty() || $services->isEmpty())
            <div class="rounded-md border border-[#f0dfb8] bg-[#fff9eb] px-4 py-3 text-sm text-[#765214]">
                Antes de agendar necesitas al menos un cliente, un profesional activo y un servicio activo.
            </div>
        @endif

        @if ($availabilityWarnings !== [])
            <div class="mt-4 rounded-md border border-[#f0dfb8] bg-[#fff9eb] px-4 py-3 text-sm text-[#765214]">
                <p class="font-bold">Disponibilidad por revisar</p>
                <ul class="mt-2 list-disc space-y-1 pl-5">
                    @foreach ($availabilityWarnings as $warning)
                        <li>{{ $warning }}</li>
                    @endforeach
                </ul>
            </div>
        @elseif ($selectedService && $selectedProfessional && $selectedDate && $selectedTime)
            <div class="mt-4 rounded-md border border-[#cfe4da] bg-[#edf7f4] px-4 py-3 text-sm font-semibold text-[#245f57]">
                El horario seleccionado no muestra conflictos conocidos.
            </div>
        @endif

        <form method="POST" action="{{ $appointment->exists ? route('agenda.update', $appointment) : route('agenda.store') }}" class="mt-5 grid gap-4 sm:grid-cols-2">
            @csrf
            @if ($appointment->exists)
                @method('PUT')
            @endif

            <div>
                <label class="trebbia-label" for="date">Fecha</label>
                <input class="trebbia-input" id="date" type="date" name="date" value="{{ $selectedDate }}" required>
            </div>
            <div>
                <label class="trebbia-label" for="starts_at">Hora inicial</label>
                <input class="trebbia-input" id="starts_at" type="time" name="starts_at" value="{{ $selectedTime }}" required>
            </div>
            <div>
                <label class="trebbia-label" for="client_id">Cliente</label>
                <select class="trebbia-input" id="client_id" name="client_id">
                    <option value="">Sin cliente</option>
                    @foreach ($clients as $client)
                        <option value="{{ $client->id }}" @selected((string) $selectedClient === (string) $client->id)>{{ $client->name }}</option>
                    @endforeach
                </select>
            </div>
            <div>
                <label class="trebbia-label" for="service_id">Servicio</label>
                <select class="trebbia-input" id="service_id" name="service_id" required>
                    <option value="">Seleccionar</option>
                    @foreach ($services as $service)
                        <option value="{{ $service->id }}" @selected((string) $selectedService === (string) $service->id)>{{ $service->name }} - {{ $service->duration_minutes }} min</option>
                    @endforeach
                </select>
            </div>
            <div>
                <label class="trebbia-label" for="professional_id">Profesional</label>
                <select class="trebbia-input" id="professional_id" name="professional_id" required>
                    <option value="">Seleccionar</option>
                    @foreach ($professionals as $professional)
                        <option value="{{ $professional->id }}" @selected((string) $selectedProfessional === (string) $professional->id)>{{ $professional->name }}</option>
                    @endforeach
                </select>
                @if ($professionals->isNotEmpty())
                    <p class="mt-2 text-xs text-[#64716d]">
                        @foreach ($professionals as $professional)
                            {{ $professional->name }}: {{ $professional->services->isNotEmpty() ? $professional->services->pluck('name')->join(', ') : 'todos sin asignacion especifica' }}@if (! $loop->last) | @endif
                        @endforeach
                    </p>
                @endif
            </div>
            <div>
                <label class="trebbia-label" for="resource_id">Recurso</label>
                <select class="trebbia-input" id="resource_id" name="resource_id">
                    <option value="">Sin recurso</option>
                    @foreach ($resources as $resource)
                        <option value="{{ $resource->id }}" @selected((string) $selectedResource === (string) $resource->id)>{{ $resource->name }}</option>
                    @endforeach
                </select>
            </div>
            <div>
                <label class="trebbia-label" for="branch_id">Sede</label>
                <select class="trebbia-input" id="branch_id" name="branch_id">
                    <option value="">Sin sede</option>
                    @foreach ($branches as $branch)
                        <option value="{{ $branch->id }}" @selected((string) $selectedBranch === (string) $branch->id)>{{ $branch->name }}</option>
                    @endforeach
                </select>
            </div>
            <div>
                <label class="trebbia-label" for="status">Estado</label>
                <select class="trebbia-input" id="status" name="status">
                    @foreach ($statuses as $value => $label)
                        <option value="{{ $value }}" @selected($selectedStatus === $value)>{{ $label }}</option>
                    @endforeach
                </select>
            </div>
            <div class="sm:col-span-2">
                <label class="trebbia-label" for="notes">Notas</label>
                <textarea class="trebbia-input" id="notes" name="notes" rows="4">{{ old('notes', $appointment->notes) }}</textarea>
            </div>
            <div class="flex flex-col gap-3 sm:col-span-2 sm:flex-row">
                <button class="trebbia-button" @disabled($professionals->isEmpty() || $services->isEmpty())>Guardar cita</button>
                <a class="trebbia-button trebbia-button-secondary" href="{{ route('agenda.index', ['date' => $selectedDate]) }}">Cancelar</a>
            </div>
        </form>
    </div>

    @if ($appointment->exists)
        <div class="trebbia-card mt-6 max-w-4xl p-6">
            <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                <div>
                    <h2 class="text-lg font-bold">Recordatorios</h2>
                    <p class="mt-1 text-sm text-[#64716d]">Control operativo de avisos asociados a esta cita.</p>
                </div>
                <a class="trebbia-button trebbia-button-secondary" href="{{ route('automations.index') }}">Ir a automatizaciones</a>
            </div>

            <div class="mt-4 space-y-3">
                @forelse ($reminders as $reminder)
                    <div class="grid gap-3 rounded-md border border-[#e1e6e0] p-4 md:grid-cols-[1fr_8rem_8rem] md:items-center">
                        <div>
                            <p class="font-bold">{{ $reminder->template?->name ?: 'Recordatorio' }}</p>
                            <p class="mt-1 text-sm text-[#64716d]">{{ $reminder->scheduled_for->format('d/m/Y H:i') }} - {{ ucfirst($reminder->channel) }}</p>
                        </div>
                        <p class="text-sm font-semibold text-[#53615d]">{{ ucfirst($reminder->status) }}</p>
                        <p class="text-sm text-[#64716d]">{{ $reminder->sent_at?->format('d/m/Y H:i') ?: 'Sin envio' }}</p>
                    </div>
                @empty
                    <p class="rounded-md border border-dashed border-[#cfd8d2] p-4 text-sm text-[#64716d]">Esta cita aun no tiene recordatorios.</p>
                @endforelse
            </div>
        </div>
    @endif
@endsection
