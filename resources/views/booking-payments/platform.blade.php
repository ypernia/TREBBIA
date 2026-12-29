@extends('layouts.admin')
@section('page-title', 'Pagos y recaudos')
@section('content')
<form method="POST" action="{{ route('admin.booking-payments.grant', $business) }}" class="trebbia-card max-w-2xl space-y-4 p-6">
    @csrf @method('PUT')
    @include('partials.errors')
    <h2 class="text-xl font-bold">{{ $business->name }}</h2>
    <label class="block">Modalidad comercial
        <select name="grant_mode" class="trebbia-input">
            @foreach ($grants as $value => $label)
                <option value="{{ $value }}" @selected(old('grant_mode', $setting?->grant_mode ?? 'disabled') === $value)>{{ $label }}</option>
            @endforeach
        </select>
    </label>
    <label class="block">Precio mensual del adicional (pesos COP)
        <input class="trebbia-input" type="number" min="1" name="monthly_fee_cop" value="{{ old('monthly_fee_cop', $setting?->monthly_fee_minor === null ? '' : intdiv($setting->monthly_fee_minor, 100)) }}">
    </label>
    <label class="block">Último día de prueba o cortesía (hora del negocio)
        <input class="trebbia-input" type="date" name="expires" value="{{ old('expires', $setting?->grant_expires_at?->setTimezone($business->timezone)->format('Y-m-d')) }}">
    </label>
    <label class="block">Motivo del cambio <input class="trebbia-input" name="reason" required maxlength="300"></label>
    <button class="trebbia-button">Guardar asignación</button>
</form>
@endsection
