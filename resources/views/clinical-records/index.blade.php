@extends('layouts.app')

@section('title', 'Historia clínica | TREBBIA')
@section('eyebrow', $business->name)
@section('page-title', 'Historia clínica')

@section('content')
    @if ($writable)
    <div class="mb-5 flex flex-wrap gap-2">
        <a class="trebbia-button" href="{{ route('clinical-records.create') }}">Nueva historia clínica</a>
        <a class="trebbia-button trebbia-button-secondary" href="{{ route('clinical-records.create', ['kind' => 'progress']) }}">Nueva evolución</a>
        @if ($managesTemplates)
            <a class="trebbia-button trebbia-button-secondary" href="{{ route('clinical-records.templates') }}">Gestionar plantillas</a>
        @endif
    </div>
    @else
        <p class="mb-4 text-sm">Consulta de expedientes autorizados. La edición requiere que el módulo y la membresía estén activos.</p>
    @endif
    <div class="mb-5 grid grid-cols-2 gap-3 lg:grid-cols-5">
        @foreach ($stats as $label => $value)
            <div class="trebbia-card p-4"><p class="text-sm">{{ $label }}</p><p class="text-2xl font-bold">{{ $value }}</p></div>
        @endforeach
    </div>
    <section class="trebbia-card p-4 sm:p-6">
        <form class="mb-5 flex flex-wrap items-end gap-2">
            <div class="min-w-0 flex-1">
                <label class="trebbia-label" for="chart-search">Buscar expediente</label>
                <input class="trebbia-input" id="chart-search" name="q" value="{{ $search }}" placeholder="Paciente, documento, teléfono, correo o número">
            </div>
            <button class="trebbia-button trebbia-button-secondary">Buscar</button>
        </form>
        <div class="space-y-3">
            @forelse ($charts as $chart)
                <article class="grid gap-3 rounded-md border border-[#d7ddd7] p-4 md:grid-cols-3 md:items-center">
                    <div class="min-w-0 break-words">
                        <a class="font-bold text-[#245f57]" href="{{ route('clinical-records.show', $chart) }}">{{ $chart->client->name }}</a>
                        <p class="text-sm">{{ $chart->identifier() }} · {{ $chart->client->document_number ?: 'Sin documento' }}</p>
                    </div>
                    <div class="text-sm">
                        <p>Última atención {{ $chart->latestRecord?->record_date?->format('d/m/Y') ?? 'Sin registros' }}</p>
                        <p>{{ $chart->latestRecord?->professional?->name ?? 'Profesional sin identificar' }}</p>
                    </div>
                    <p class="text-sm">Tratamientos activos: {{ $chart->active_treatments_count }}</p>
                </article>
            @empty
                <p class="text-sm">No hay expedientes autorizados para esta búsqueda.</p>
            @endforelse
        </div>
        <div class="mt-4">{{ $charts->links() }}</div>
    </section>
@endsection
