@extends('layouts.app')

@section('title', 'Registro clínico | TREBBIA')
@section('eyebrow', $business->name)
@section('page-title', $record ? 'Continuar borrador' : 'Registrar atención')

@section('content')
    @include('partials.errors')
    @php
        $selectedPatient = $patient?->only(['id', 'name', 'document_number', 'email', 'phone', 'birthdate']);
        $kinds = \App\Http\Controllers\ClinicalRecordController::KINDS;
        $fields = \App\Http\Controllers\ClinicalRecordController::FIELDS;
        $date = $appointment?->localStart($business->timezone) ?? now($business->timezone);
    @endphp

    <section class="trebbia-card sticky top-0 z-10 mb-4 p-4">
        <div class="flex flex-wrap justify-between gap-2">
            <strong id="clinical-patient-name">{{ $patient?->name ?? 'Selecciona un paciente' }}</strong>
            <span><span id="clinical-chart-number">{{ $chart?->identifier() ?? 'Expediente por vincular' }}</span> · {{ $professional->name }} · {{ $record ? 'Borrador' : 'En preparación' }}</span>
        </div>
        <p id="clinical-patient-detail" class="mt-1 break-words text-sm"></p>
        <a id="clinical-chart-link" class="text-sm font-bold text-[#245f57]" @if($chart) href="{{ route('clinical-records.show', $chart) }}" @else hidden @endif>Abrir expediente existente</a>
        @if ($appointment)
            <p class="text-sm">Cita: {{ $appointment->service?->name }} · {{ $date->format('d/m/Y H:i') }} ({{ $business->timezone }})</p>
        @endif
    </section>

    @unless ($patient)
        <section id="clinical-patient-picker" class="trebbia-card mb-4 p-4">
            <label class="trebbia-label" for="clinical-patient-search">Buscar paciente por nombre, documento, teléfono o correo</label>
            <input class="trebbia-input" id="clinical-patient-search" type="search" autocomplete="off">
            <p id="clinical-patient-status" class="my-2 text-sm" role="status"></p>
            <div id="clinical-patient-results" class="flex flex-wrap gap-2"></div>
            <button type="button" id="clinical-context-retry" class="trebbia-button trebbia-button-secondary mt-3" hidden>Reintentar carga del expediente</button>
            <button type="button" id="new-clinical-patient" class="trebbia-button trebbia-button-secondary mt-3">Crear paciente</button>
            <dialog id="clinical-patient-dialog" class="trebbia-card max-h-[90vh] w-[min(92vw,30rem)] overflow-y-auto p-5">
                <form id="clinical-patient-create" class="space-y-3">
                    @csrf
                    <h2 class="text-lg font-bold">Nuevo paciente</h2>
                    <p id="clinical-patient-errors" role="alert" class="text-sm text-red-800"></p>
                    @foreach (['name' => ['Nombre', 'text'], 'document_number' => ['Documento', 'text'], 'birthdate' => ['Nacimiento', 'date'], 'email' => ['Correo', 'email'], 'phone' => ['Teléfono', 'tel']] as $key => [$label, $type])
                        <label class="block">{{ $label }}
                            <input class="trebbia-input" type="{{ $type }}" name="{{ $key }}" @required(in_array($key, ['name', 'document_number']))>
                        </label>
                    @endforeach
                    <div class="flex flex-wrap gap-2">
                        <button class="trebbia-button">Crear y vincular</button>
                        <button type="button" id="close-patient-dialog" class="trebbia-button trebbia-button-secondary">Cerrar</button>
                    </div>
                </form>
            </dialog>
        </section>
    @endunless

    <form id="clinical-attention" class="trebbia-card space-y-5 p-4 sm:p-6" method="POST"
          action="{{ $record ? route('clinical-records.draft.update', [$chart, $record]) : route('clinical-records.save') }}">
        @csrf
        @if ($record)
            @method('PUT')
        @endif
        <input type="hidden" name="draft_key" value="{{ old('draft_key', (string) \Illuminate\Support\Str::uuid()) }}">
        <input type="hidden" name="draft_revision" value="{{ $record?->draft_revision }}">
        <input type="hidden" id="clinical-client-id" name="client_id" value="{{ $patient?->id }}">
        @if ($appointment)
            <input type="hidden" name="appointment_id" value="{{ $appointment->id }}">
        @endif
        <div class="grid gap-4 sm:grid-cols-2">
            <label>Fecha de atención <span aria-hidden="true">*</span>
                <input class="trebbia-input" name="record_date" type="date" value="{{ old('record_date', $record?->record_date?->toDateString() ?? $date->toDateString()) }}" required>
            </label>
            <div>
                <input type="hidden" name="kind" value="{{ $kind }}">
                <input type="hidden" name="template_version" value="{{ \Illuminate\Support\Facades\Crypt::encryptString($business->id.':'.$kind.':'.($version ?? 0)) }}">
                <p class="font-bold">{{ $kinds[$kind] }}</p>
                @unless ($record)
                    <div id="clinical-kind-links" class="flex flex-wrap gap-2 text-sm">
                        @foreach (array_diff_key($kinds, [$kind => true]) as $option => $label)
                            <a class="font-bold text-[#245f57]" href="{{ route('clinical-records.create', array_filter(['kind' => $option, 'client_id' => $patient?->id, 'appointment_id' => $appointment?->id])) }}">{{ $label }}</a>
                        @endforeach
                    </div>
                @endunless
            </div>
        </div>
        @unless ($record)
            <details id="clinical-treatment-fields" class="rounded-md border border-[#d7ddd7] p-3" @if($treatments->isNotEmpty()) open @endif>
                <summary class="cursor-pointer font-bold">Tratamiento</summary>
                <div class="mt-3 grid gap-3 sm:grid-cols-2">
                        <label id="clinical-treatment-choice" @if($treatments->isEmpty()) hidden @endif>Continuar tratamiento
                            <select class="trebbia-input" name="treatment_id" id="clinical-treatment-id">
                                <option value="">Sin vincular o crear uno nuevo</option>
                                @foreach ($treatments as $treatment)
                                    <option value="{{ $treatment->id }}" @selected((string) old('treatment_id') === (string) $treatment->id)>{{ $treatment->name }}</option>
                                @endforeach
                            </select>
                        </label>
                    <label>Nombre del nuevo tratamiento
                        <input class="trebbia-input" name="treatment_name" value="{{ old('treatment_name') }}" maxlength="140">
                    </label>
                    <label>Especialidad
                        <input class="trebbia-input" name="specialty" value="{{ old('specialty', $business->industry) }}" maxlength="100">
                    </label>
                    <label>Sesiones previstas
                        <input class="trebbia-input" type="number" name="planned_sessions" value="{{ old('planned_sessions') }}" min="1" max="1000">
                    </label>
                </div>
            </details>
        @endunless
        <div class="grid gap-4 md:grid-cols-2">
            @foreach ($fields as $key => $label)
                <label>{{ $label }}
                    @if ($key === 'pain_scale')
                        <input class="trebbia-input" type="number" name="{{ $key }}" min="0" max="10" value="{{ old($key, $record?->$key) }}">
                    @elseif ($key === 'reason_for_visit')
                        <input class="trebbia-input" name="{{ $key }}" maxlength="180" value="{{ old($key, $record?->$key) }}">
                    @else
                        <textarea class="trebbia-input" name="{{ $key }}" rows="3" maxlength="5000">{{ old($key, $record?->$key) }}</textarea>
                    @endif
                </label>
            @endforeach
        </div>
        @if ($schema)
            <details class="rounded-md border border-[#d7ddd7] p-3" open>
                <summary class="cursor-pointer font-bold">Formulario clínico</summary>
                <div class="mt-3 grid gap-4 sm:grid-cols-2">
                    @foreach ($schema as $field)
                        @php($value = old('answers.'.$field['key'], $record?->template_answers[$field['key']] ?? ''))
                        <label>{{ $field['label'] }} @if($field['required']) <span aria-label="Obligatorio al finalizar">*</span> @endif
                            @if ($field['type'] === 'yes_no')
                                <select class="trebbia-input" name="answers[{{ $field['key'] }}]">
                                    <option value="">Selecciona</option>
                                    <option value="yes" @selected($value === 'yes')>Sí</option>
                                    <option value="no" @selected($value === 'no')>No</option>
                                </select>
                            @elseif ($field['type'] === 'number')
                                <input class="trebbia-input" type="number" step="any" name="answers[{{ $field['key'] }}]" value="{{ $value }}">
                            @else
                                <textarea class="trebbia-input" name="answers[{{ $field['key'] }}]" maxlength="5000">{{ $value }}</textarea>
                            @endif
                        </label>
                    @endforeach
                </div>
            </details>
        @endif
        <p id="clinical-autosave-status" role="status" class="text-sm"></p>
        <div class="flex flex-wrap gap-2 border-t border-[#d7ddd7] pt-4">
            <button class="trebbia-button trebbia-button-secondary" name="status" value="draft" @disabled(!$patient)>Guardar borrador</button>
            <button class="trebbia-button" name="status" value="final" @disabled(!$patient)>Finalizar atención</button>
            <button class="trebbia-button trebbia-button-secondary" name="status" value="final" data-schedule-next @disabled(!$patient)>Finalizar y agendar próxima cita</button>
            <input type="hidden" name="schedule_next" value="0">
        </div>
    </form>

    <script>
        (() => {
            const form = document.getElementById('clinical-attention');
            const patientId = document.getElementById('clinical-client-id');
            const patientName = document.getElementById('clinical-patient-name');
            const patientDetail = document.getElementById('clinical-patient-detail');
            let changed = false;
            let selected = @js($selectedPatient);
            const chartLink = document.getElementById('clinical-chart-link');
            const chartNumber = document.getElementById('clinical-chart-number');
            const treatmentChoice = document.getElementById('clinical-treatment-choice');
            const treatmentId = document.getElementById('clinical-treatment-id');
            const businessDate = @js(now($business->timezone)->toDateString());
            const retryContext = document.getElementById('clinical-context-retry');
            let contextRequest;
            let saving = false;
            let saveTimer;
            let changeVersion = 0;
            let staleDraft = false;
            let creating = false;
            const saveStatus = document.getElementById('clinical-autosave-status');
            const patientPicker = document.getElementById('clinical-patient-picker');
            const treatmentFields = document.getElementById('clinical-treatment-fields');
            function selectPatient(patient) {
                if (saving || (form.elements._method && selected?.id !== patient.id)) return;
                if (selected && String(selected.id) !== String(patient.id) &&
                    !window.confirm('¿Cambiar el paciente? Se descartarán los datos de la atención que estás preparando.')) return;
                if (selected && String(selected.id) !== String(patient.id)) form.reset();
                selected = patient;
                patientId.value = patient.id;
                patientName.textContent = patient.name;
                const birth = patient.birthdate?.slice(0, 10);
                const age = birth ? Number(businessDate.slice(0, 4)) - Number(birth.slice(0, 4))
                    - Number(businessDate.slice(5) < birth.slice(5)) : null;
                patientDetail.textContent = [patient.document_number, patient.phone, patient.email,
                    age !== null && age >= 0 ? age + ' años' : null].filter(Boolean).join(' · ');
                form.querySelectorAll('button[name="status"]').forEach(button => button.disabled = false);
                if (retryContext) loadPatientContext(patient);
                if (changed) scheduleAutosave();
            }
            function loadPatientContext(patient) {
                contextRequest?.abort();
                contextRequest = new AbortController();
                retryContext.hidden = true;
                chartLink.hidden = true;
                chartNumber.textContent = 'Buscando expediente…';
                treatmentChoice.hidden = true;
                treatmentId.replaceChildren(new Option('Sin vincular o crear uno nuevo', ''));
                const url = @js(route('clinical-records.patients.context', ['cliente' => '__patient__']));
                fetch(url.replace('__patient__', encodeURIComponent(patient.id)), {
                    headers: {Accept: 'application/json'}, signal: contextRequest.signal,
                })
                    .then(response => {
                        if (!response.ok) throw Error();
                        return response.json();
                    })
                    .then(context => {
                        if (selected?.id !== patient.id) return;
                        chartNumber.textContent = context.number || 'Expediente por vincular';
                        if (!context.url) return;
                        chartLink.href = context.url;
                        chartLink.hidden = false;
                        context.treatments.forEach(treatment => treatmentId.add(new Option(treatment.name, treatment.id)));
                        treatmentChoice.hidden = !context.treatments.length;
                    })
                    .catch(error => {
                        if (error.name === 'AbortError' || selected?.id !== patient.id) return;
                        chartNumber.textContent = 'No se pudo cargar el expediente';
                        retryContext.hidden = false;
                    });
            }
            retryContext?.addEventListener('click', () => loadPatientContext(selected));
            if (selected) selectPatient(selected);
            function scheduleAutosave() {
                clearTimeout(saveTimer);
                if (patientId.value && !staleDraft) saveTimer = setTimeout(saveDraft, 15000);
            }

            async function saveDraft() {
                if (!changed || saving || staleDraft || !patientId.value) return;
                if (creating || (retryContext && chartNumber.textContent === 'Buscando expediente…')) {
                    scheduleAutosave();
                    return;
                }
                const version = changeVersion;
                const data = new FormData(form);
                data.set('status', 'draft');
                saving = true;
                if (patientPicker) patientPicker.inert = true;
                if (treatmentFields) treatmentFields.inert = true;
                saveStatus.textContent = 'Guardando borrador…';
                try {
                    const response = await fetch(form.action, {
                        method: 'POST', headers: {Accept: 'application/json'}, body: data,
                    });
                    if (response.status === 409) {
                        staleDraft = true;
                        saveStatus.textContent = 'Este borrador cambió. Consulta la versión guardada en Historia clínica.';
                        return;
                    }
                    if (!response.ok || response.redirected) throw Error();
                    const draft = await response.json();
                    form.action = draft.action;
                    if (!form.elements._method) {
                        const method = document.createElement('input');
                        method.type = 'hidden';
                        method.name = '_method';
                        method.value = 'PUT';
                        form.append(method);
                    }
                    form.elements.draft_revision.value = draft.revision;
                    chartNumber.textContent = draft.chart;
                    if (patientPicker) {
                        patientPicker.hidden = true;
                        contextRequest?.abort();
                        chartLink.hidden = true;
                    }
                    document.getElementById('clinical-kind-links')?.remove();
                    if (treatmentFields) {
                        treatmentFields.querySelectorAll('input, select').forEach(control => control.disabled = true);
                        treatmentFields.querySelector('summary').textContent = 'Tratamiento al iniciar la atención';
                    }
                    history.replaceState(null, '', draft.edit);
                    changed = version !== changeVersion;
                    saveStatus.textContent = changed ? 'Hay cambios pendientes.' : 'Borrador guardado';
                    if (changed) scheduleAutosave();
                } catch {
                    saveStatus.textContent = 'No se pudo guardar automáticamente. Revisa los campos y pulsa Guardar borrador.';
                } finally {
                    saving = false;
                    if (patientPicker) patientPicker.inert = false;
                    if (treatmentFields) treatmentFields.inert = false;
                }
            }

            form.addEventListener('input', () => {
                changed = true;
                changeVersion++;
                scheduleAutosave();
            });
            window.addEventListener('beforeunload', event => {
                if (changed) event.preventDefault();
            });
            form.addEventListener('submit', event => {
                if (!patientId.value || saving || staleDraft) {
                    event.preventDefault();
                    return;
                }
                clearTimeout(saveTimer);
                form.elements.schedule_next.value = event.submitter?.hasAttribute('data-schedule-next') ? '1' : '0';
                changed = false;
            });

            const search = document.getElementById('clinical-patient-search');
            if (!search) return;
            const results = document.getElementById('clinical-patient-results');
            const status = document.getElementById('clinical-patient-status');
            const dialog = document.getElementById('clinical-patient-dialog');
            const create = document.getElementById('clinical-patient-create');
            const errors = document.getElementById('clinical-patient-errors');
            const createButton = create.querySelector('button:not([type="button"])');
            let timer;
            let controller;
            search.addEventListener('input', () => {
                clearTimeout(timer);
                controller?.abort();
                results.replaceChildren();
                const query = search.value.trim();
                status.textContent = '';
                if (query.length < 2) return;
                timer = setTimeout(async () => {
                    controller = new AbortController();
                    try {
                        const url = new URL(@js(route('clinical-records.patients')), window.location.href);
                        url.searchParams.set('q', query);
                        const response = await fetch(url, {headers: {Accept: 'application/json'}, signal: controller.signal});
                        if (!response.ok) throw Error();
                        const patients = await response.json();
                        if (search.value.trim() !== query) return;
                        status.textContent = patients.length ? '' : 'No se encontraron pacientes activos.';
                        patients.forEach(patient => {
                            const button = document.createElement('button');
                            button.type = 'button';
                            button.className = 'trebbia-button trebbia-button-secondary';
                            button.textContent = [patient.name, patient.document_number].filter(Boolean).join(' · ');
                            button.addEventListener('click', () => selectPatient(patient));
                            results.append(button);
                        });
                    } catch (error) {
                        if (error.name !== 'AbortError') status.textContent = 'No se pudo completar la búsqueda.';
                    }
                }, 250);
            });
            document.getElementById('new-clinical-patient').onclick = () => dialog.showModal();
            document.getElementById('close-patient-dialog').onclick = () => dialog.close();
            create.addEventListener('submit', async event => {
                event.preventDefault();
                if (creating || saving || form.elements._method) return;
                creating = true;
                errors.textContent = '';
                createButton.disabled = true;
                try {
                    const response = await fetch(@js(route('clinical-records.patients.store')), {
                        method: 'POST', headers: {Accept: 'application/json'}, body: new FormData(create),
                    });
                    const payload = await response.json();
                    if (!response.ok) {
                        errors.textContent = Object.values(payload.errors ?? {}).flat().join(' ') || 'No se pudo crear el paciente.';
                        return;
                    }
                    selectPatient(payload);
                    create.reset();
                    dialog.close();
                } catch {
                    errors.textContent = 'No se pudo crear el paciente.';
                } finally {
                    creating = false;
                    createButton.disabled = false;
                }
            });
        })();
    </script>
@endsection
