@extends('layouts.app')

@section('title', 'Plantillas clínicas | TREBBIA')
@section('eyebrow', $business->name)
@section('page-title', 'Plantillas clínicas')

@section('content')
    <div class="mb-4 flex flex-wrap gap-2">
        <a class="trebbia-button trebbia-button-secondary" href="{{ route('clinical-records.index') }}">Volver a expedientes</a>
        @foreach ($kinds as $key => $label)
            <a class="trebbia-button {{ $key === $kind ? '' : 'trebbia-button-secondary' }}" href="{{ route('clinical-records.templates', ['kind' => $key]) }}">{{ $label }}</a>
        @endforeach
    </div>
    <section class="trebbia-card p-4 sm:p-6">
        @include('partials.errors')
        <h2 class="text-xl font-bold">{{ $kinds[$kind] }}</h2>
        <p class="mb-4 mt-2 text-sm">La nueva versión se usará en las próximas atenciones de este tipo. Los registros anteriores conservan su formulario.</p>
        <form method="POST" action="{{ route('clinical-records.templates.publish') }}" id="clinical-template">
            @csrf
            <input type="hidden" name="kind" value="{{ $kind }}">
            <div class="space-y-3" id="clinical-template-fields"></div>
            <div class="mt-4 flex flex-wrap gap-2">
                <button type="button" class="trebbia-button trebbia-button-secondary" id="clinical-template-add">Agregar campo</button>
                <button class="trebbia-button">Publicar versión</button>
            </div>
        </form>
    </section>
    <template id="clinical-template-row">
        <fieldset class="grid gap-2 rounded-md border border-[#d7ddd7] p-3 sm:grid-cols-2">
            <label>Nombre del campo<input class="trebbia-input" data-field="label" maxlength="100" required></label>
            <label>Tipo de respuesta
                <select class="trebbia-input" data-field="type">
                    <option value="text">Texto</option><option value="number">Número</option><option value="yes_no">Sí / No</option>
                </select>
            </label>
            <label class="self-center"><input type="checkbox" data-field="required" value="1"> Obligatorio al finalizar</label>
            <div class="flex flex-wrap gap-2">
                <button class="trebbia-button trebbia-button-secondary" type="button" data-move="up">Subir</button>
                <button class="trebbia-button trebbia-button-secondary" type="button" data-move="down">Bajar</button>
                <button class="trebbia-button trebbia-button-secondary" type="button" data-remove>Quitar</button>
            </div>
        </fieldset>
    </template>
    <script>
        (() => {
            const form = document.getElementById('clinical-template');
            const fields = document.getElementById('clinical-template-fields');
            const row = document.getElementById('clinical-template-row');
            const add = document.getElementById('clinical-template-add');
            const initial = Object.values(@js(old('fields', $schema)));
            function insert(field = {}) {
                if (fields.children.length >= 40) return;
                const item = row.content.firstElementChild.cloneNode(true);
                item.querySelector('[data-field="label"]').value = field.label ?? '';
                item.querySelector('[data-field="type"]').value = field.type ?? 'text';
                item.querySelector('[data-field="required"]').checked = Boolean(field.required);
                item.querySelector('[data-remove]').onclick = () => item.remove();
                item.querySelector('[data-move="up"]').onclick = () => {
                    if (item.previousElementSibling) fields.insertBefore(item, item.previousElementSibling);
                };
                item.querySelector('[data-move="down"]').onclick = () => {
                    if (item.nextElementSibling) fields.insertBefore(item.nextElementSibling, item);
                };
                fields.append(item);
            }
            initial.forEach(insert);
            if (!fields.children.length) insert();
            add.onclick = () => insert();
            form.addEventListener('submit', event => {
                if (!fields.children.length) {
                    event.preventDefault();
                    insert();
                    fields.querySelector('input').focus();
                    return;
                }
                Array.from(fields.children).forEach((item, index) => {
                    item.querySelectorAll('[data-field]').forEach(input => {
                        input.name = 'fields[' + index + '][' + input.dataset.field + ']';
                    });
                });
            });
        })();
    </script>
@endsection
