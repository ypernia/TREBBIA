@extends('layouts.app')

@section('title', $chart->identifier().' | TREBBIA')
@section('eyebrow', $business->name)
@section('page-title', $chart->identifier())

@section('content')
    @include('partials.errors')
    <section class="trebbia-card mb-4 p-5">
        <h2 class="text-xl font-bold">{{ $chart->client->name }}</h2>
        <dl class="mt-2 grid gap-2 break-words text-sm sm:grid-cols-2">
            <div><dt class="font-bold">Documento</dt><dd>{{ $chart->client->document_number ?: 'Sin registro' }}</dd></div>
            <div><dt class="font-bold">Nacimiento</dt><dd>{{ $chart->client->birthdate?->format('d/m/Y') ?? 'Sin registro' }}</dd></div>
            <div><dt class="font-bold">Teléfono</dt><dd>{{ $chart->client->phone ?: 'Sin registro' }}</dd></div>
            <div><dt class="font-bold">Correo</dt><dd>{{ $chart->client->email ?: 'Sin registro' }}</dd></div>
        </dl>
        <div class="mt-4 flex flex-wrap gap-2">
            <a class="trebbia-button trebbia-button-secondary" href="{{ route('clinical-records.index') }}">Volver a expedientes</a>
            @if ($writable)
                @if (!$chart->client->trashed() && $chart->client->is_active)
                    <a class="trebbia-button" href="{{ route('clinical-records.create', ['client_id' => $chart->client_id, 'kind' => 'progress']) }}">Registrar evolución</a>
                @endif
            @endif
        </div>
    </section>
    <section class="trebbia-card mb-4 space-y-3 p-5">
        <h2 class="text-lg font-bold">Tratamientos</h2>
        @forelse ($treatments as $treatment)
            <article class="rounded-md border border-[#d7ddd7] p-3">
                <h3 class="font-bold">{{ $treatment->name }}</h3>
                <p>{{ $treatment->specialty }} · {{ $treatment->professional?->name }} · {{ \App\Models\ClinicalTreatment::STATUSES[$treatment->status] }}</p>
                <p class="text-sm">Sesiones registradas {{ $treatment->completed_sessions }}{{ $treatment->planned_sessions ? ' de '.$treatment->planned_sessions : '' }} · Inicio {{ $treatment->started_on }}</p>
                @if ($treatment->closure_reason)
                    <p class="whitespace-pre-wrap break-words text-sm">{{ $treatment->closed_on }} · {{ $treatment->closure_reason }}</p>
                @endif
                @if ($writable && $professional->id === $treatment->professional_id && in_array($treatment->status, ['active', 'suspended']))
                    <details class="mt-3">
                        <summary class="cursor-pointer text-sm font-bold">Cambiar estado</summary>
                        <form method="POST" class="mt-2 grid gap-2" action="{{ route('clinical-records.treatments.update', [$chart, $treatment]) }}">
                            @csrf
                            @method('PATCH')
                            <label>Estado
                                <select class="trebbia-input" name="status">
                                    @foreach (\App\Models\ClinicalTreatment::STATUSES as $key => $label)
                                        <option value="{{ $key }}" @selected($key === $treatment->status)>{{ $label }}</option>
                                    @endforeach
                                </select>
                            </label>
                            <label>Motivo (obligatorio al finalizar o cancelar)
                                <textarea class="trebbia-input" name="closure_reason" maxlength="2500"></textarea>
                            </label>
                            <button class="trebbia-button trebbia-button-secondary justify-self-start">Guardar estado</button>
                        </form>
                    </details>
                @endif
            </article>
        @empty
            <p class="text-sm">Aún no hay tratamientos vinculados.</p>
        @endforelse
    </section>
    <section class="trebbia-card space-y-3 p-5">
        <h2 class="text-lg font-bold">Atenciones y adendas</h2>
        <form class="flex flex-wrap items-end gap-2">
            <label>Estado
                <select class="trebbia-input" name="status">
                    <option value="">Todos</option>
                    <option value="draft" @selected(request('status') === 'draft')>Borradores</option>
                    <option value="final" @selected(request('status') === 'final')>Finalizados</option>
                </select>
            </label>
            <label>Desde <input class="trebbia-input" type="date" name="from" value="{{ request('from') }}"></label>
            <button class="trebbia-button trebbia-button-secondary">Filtrar</button>
        </form>
        @forelse ($records as $record)
            <details class="rounded-md border border-[#d7ddd7] p-3">
                <summary class="cursor-pointer font-bold">
                    {{ $record->record_date->format('d/m/Y') }} ·
                    {{ $record->original_record_id ? 'Adenda al registro #'.$record->original_record_id : (\App\Http\Controllers\ClinicalRecordController::KINDS[$record->kind] ?? 'Registro clínico') }}
                    · {{ \App\Models\ClinicalRecord::statusLabels()[$record->status] ?? $record->status }}
                </summary>
                <div class="mt-3 space-y-3 break-words text-sm">
                    <p>Registro #{{ $record->id }} · {{ $record->professional?->name ?? 'Profesional sin identificar' }}</p>
                    @if ($record->appointment)
                        <p>Cita: {{ $record->appointment->service?->name }} · {{ $record->appointment->localStart($business->timezone)->format('d/m/Y H:i') }}</p>
                    @endif
                    @foreach (\App\Http\Controllers\ClinicalRecordController::FIELDS as $key => $label)
                        @if ($record->$key !== null)
                            <p class="whitespace-pre-wrap"><strong>{{ $label }}</strong><br>{{ $record->$key }}</p>
                        @endif
                    @endforeach
                    @foreach ($record->template_schema ?? [] as $field)
                        @if (isset($record->template_answers[$field['key']]))
                            @php($answer = $record->template_answers[$field['key']])
                            <p class="whitespace-pre-wrap"><strong>{{ $field['label'] }}</strong><br>{{ $field['type'] === 'yes_no' ? ($answer === 'yes' ? 'Sí' : 'No') : $answer }}</p>
                        @endif
                    @endforeach
                    @if ($writable && $record->status === 'draft' && $record->author_id === $professional->user_id && $record->professional_id === $professional->id)
                        <a class="trebbia-button trebbia-button-secondary" href="{{ route('clinical-records.edit', [$chart, $record]) }}">Continuar borrador</a>
                    @elseif ($writable && $record->status === 'final' && !$record->original_record_id)
                        <form method="POST" class="grid gap-2" action="{{ route('clinical-records.addendum', [$chart, $record]) }}">
                            @csrf
                            <label>Contenido de la adenda <span aria-hidden="true">*</span>
                                <textarea class="trebbia-input" required name="evolution" maxlength="5000"></textarea>
                            </label>
                            <button class="trebbia-button trebbia-button-secondary justify-self-start">Finalizar adenda</button>
                        </form>
                    @endif
                </div>
            </details>
        @empty
            <p class="text-sm">Aún no hay registros disponibles.</p>
        @endforelse
        {{ $records->links() }}
    </section>
@endsection
