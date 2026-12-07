@extends('layouts.admin')

@section('title', 'Suscripciones | TREBBIA ADMIN')
@section('page-title', 'Suscripciones')

@section('content')
    @php
        $listUrl = request()->fullUrlWithoutQuery('manage');
        $tones = [
            'active' => 'bg-emerald-50 text-emerald-800',
            'trialing' => 'bg-sky-50 text-sky-800',
            'past_due' => 'bg-amber-50 text-amber-900',
            'trial_expired' => 'bg-rose-50 text-rose-800',
            'expired' => 'bg-rose-50 text-rose-800',
        ];
    @endphp

    <nav aria-label="Resumen de suscripciones" class="mb-5 grid grid-cols-2 gap-3 xl:grid-cols-4">
        @foreach ($summary as $key => $item)
            <a href="{{ request()->fullUrlWithQuery(['status' => $key, 'page' => null, 'manage' => null]) }}"
                @class(['rounded-lg border bg-white p-4 text-sm hover:border-[#245f57]', 'border-[#245f57]' => ($filters['status'] ?? null) === $key, 'border-slate-200' => ($filters['status'] ?? null) !== $key])
                @if (($filters['status'] ?? null) === $key) aria-current="true" @endif>
                <span class="font-semibold">{{ $item['label'] }}</span>
                <span class="mt-1 block text-2xl font-bold tabular-nums">{{ $item['count'] }}</span>
                @if ($key === 'due_soon')
                    <span class="text-xs text-slate-600">Pr&oacute;ximos 7 d&iacute;as</span>
                @endif
            </a>
        @endforeach
    </nav>

    <form method="GET" action="{{ route('admin.subscriptions.index') }}" class="mb-5 grid gap-3 sm:grid-cols-2 xl:grid-cols-[2fr_1fr_1fr_1fr_auto] xl:items-end">
        <label class="min-w-0 text-sm font-semibold">Buscar
            <input class="trebbia-input mt-1" type="search" name="q" value="{{ $filters['q'] ?? '' }}" maxlength="120" placeholder="Negocio o correo">
        </label>
        <label class="min-w-0 text-sm font-semibold">Estado
            <select class="trebbia-input mt-1" name="status">
                <option value="">Todos</option>
                @foreach ($filterLabels as $value => $label)
                    <option value="{{ $value }}" @selected(($filters['status'] ?? '') === $value)>{{ $label }}</option>
                @endforeach
            </select>
        </label>
        <label class="min-w-0 text-sm font-semibold">Plan
            <select class="trebbia-input mt-1" name="plan">
                <option value="">Todos</option>
                @foreach ($filterPlans as $plan)
                    <option value="{{ $plan->id }}" @selected((int) ($filters['plan'] ?? 0) === $plan->id)>{{ $plan->name }}</option>
                @endforeach
            </select>
        </label>
        <label class="min-w-0 text-sm font-semibold">Orden
            <select class="trebbia-input mt-1" name="sort">
                <option value="recent">M&aacute;s recientes</option>
                <option value="due" @selected(($filters['sort'] ?? '') === 'due')>Vencen primero</option>
            </select>
        </label>
        <button class="trebbia-button justify-center">Filtrar</button>
    </form>

    <div class="mb-3 flex flex-wrap items-center justify-between gap-2 text-sm text-slate-600">
        <span>{{ $subscriptions->total() }} {{ $subscriptions->total() === 1 ? 'suscripci&oacute;n' : 'suscripciones' }}</span>
        <a class="font-semibold text-[#245f57] hover:underline" href="{{ route('admin.subscriptions.index') }}">Limpiar filtros</a>
    </div>

    <section aria-label="Listado de suscripciones" class="overflow-hidden rounded-lg border border-slate-200 bg-white">
        <div aria-hidden="true" class="hidden gap-4 bg-slate-50 px-4 py-3 text-xs font-bold uppercase text-slate-600 xl:grid xl:grid-cols-[2fr_1fr_1fr_1fr_6rem]">
            <span>Negocio</span><span>Plan</span><span>Estado</span><span>Pr&oacute;xima fecha</span><span>Acci&oacute;n</span>
        </div>
        <ul class="divide-y divide-slate-200">
            @forelse ($subscriptions as $subscription)
                @php
                    $state = $subscription->status === 'trialing' && ! $subscription->isTrialing() ? 'trial_expired' : $subscription->status;
                    $isTrial = in_array($state, ['trialing', 'trial_expired'], true) || ($state === 'expired' && ! $subscription->current_period_ends_at && $subscription->trial_ends_at);
                    $periodEnd = $isTrial ? $subscription->trial_ends_at : $subscription->current_period_ends_at;
                @endphp
                <li class="grid grid-cols-2 items-center gap-4 px-4 py-4 text-sm xl:grid-cols-[2fr_1fr_1fr_1fr_6rem]">
                    <div class="col-span-2 min-w-0 wrap-anywhere xl:col-span-1">
                        @if ($subscription->business)
                            <a class="font-bold text-[#245f57] hover:underline" href="{{ route('admin.businesses.show', $subscription->business) }}">{{ $subscription->business->name }}</a>
                        @else
                            <p class="font-bold">Sin negocio</p>
                        @endif
                        <p class="text-slate-600">{{ $subscription->business?->owner?->email }}</p>
                    </div>
                    <div class="min-w-0 wrap-anywhere"><span class="block text-xs text-slate-600 xl:sr-only">Plan</span>{{ $subscription->plan?->name ?? 'Sin plan' }}</div>
                    <div class="min-w-0">
                        <span class="sr-only">Estado</span>
                        <span class="inline-block rounded-md px-2 py-1 text-xs font-bold {{ $tones[$state] ?? 'bg-slate-100 text-slate-700' }}">{{ $filterLabels[$state] ?? $state }}</span>
                    </div>
                    <div>
                        @if ($periodEnd)
                            <span class="block text-xs text-slate-600">{{ $isTrial ? 'Fin de prueba' : 'Fin del periodo' }}</span>
                            <time datetime="{{ $periodEnd->toDateString() }}" class="tabular-nums">{{ $periodEnd->format('d/m/Y') }}</time>
                        @else
                            <span class="text-slate-600">Sin fecha</span>
                        @endif
                    </div>
                    <a class="trebbia-button trebbia-button-secondary w-24 justify-center justify-self-end"
                        href="{{ request()->fullUrlWithQuery(['manage' => $subscription->id]) }}"
                        aria-label="Gestionar {{ $subscription->business?->name ?? 'suscripcion' }}">Gestionar</a>
                </li>
            @empty
                <li class="p-6 text-center text-sm text-slate-600">No hay suscripciones que coincidan con los filtros.</li>
            @endforelse
        </ul>
    </section>

    <div class="mt-5">{{ $subscriptions->links() }}</div>

    @if ($managedSubscription)
        @include('admin.subscriptions.manage', ['subscription' => $managedSubscription])
    @endif
@endsection
