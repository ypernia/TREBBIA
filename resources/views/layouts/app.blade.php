<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>@yield('title', 'TREBBIA')</title>
    <link rel="preconnect" href="https://fonts.bunny.net">
    <link href="https://fonts.bunny.net/css?family=nunito-sans:400,500,600,700" rel="stylesheet">
    @if (file_exists(public_path('build/manifest.json')) || file_exists(public_path('hot')))
        @vite(['resources/css/app.css', 'resources/js/app.js'])
    @endif
</head>
<body class="min-h-screen bg-[#f6f7f4] font-sans text-[#18211f] antialiased">
    @php
        $navigationBusiness = $activeBusiness ?? null;
        $hasCalendarProfile = auth()->check() && $navigationBusiness?->professionals()
            ->where('user_id', auth()->id())->where('is_active', true)->count() === 1;
        $nav = [
            ['label' => 'Inicio', 'icon' => 'home', 'href' => route('dashboard'), 'active' => request()->routeIs('dashboard')],
            ...(($navigationBusiness
                && (($paymentSetting = app(\App\Services\BookingPaymentPolicy::class)->setting($navigationBusiness)) && $paymentSetting->grant_mode !== 'disabled'
                    || $navigationBusiness->bookingPaymentOrders()->exists())
                && $navigationBusiness->businessUsers()->where('user_id', auth()->id())->where('is_active', true)->whereIn('role', ['owner', 'admin'])->exists())
                ? [['label' => 'Pagos y recaudos', 'icon' => 'card', 'href' => route('booking-payments.index'), 'active' => request()->routeIs('booking-payments.*')]] : []),
            ...(($hasCalendarProfile || ($navigationBusiness && \App\Support\WorkCalendarAccess::manages($navigationBusiness))) ? [
                ['label' => 'Mi calendario', 'icon' => 'calendar', 'href' => route('work-calendar.index'), 'active' => request()->routeIs('work-calendar.*')],
                ['label' => 'Disponibilidad', 'icon' => 'calendar', 'href' => route('work-breaks.index'), 'active' => request()->routeIs('work-breaks.*')],
            ] : []),
            ...collect(config('trebbia.modules'))
                ->filter(function ($item, $key) use ($navigationBusiness) {
                    $available = \App\Support\ModuleAvailability::isAvailable($key, $navigationBusiness);
                    if ($key !== 'historia_clinica') {
                        return $available;
                    }
                    $access = app(\App\Support\ClinicalAccess::class);
                    $professional = $access->professional($navigationBusiness, auth()->user());

                    return $professional && ($available || $access->charts($professional)->exists());
                })
                ->map(fn ($item, $key) => [
                'label' => $item['label'],
                'icon' => $item['icon'] ?? 'home',
                'href' => isset($item['route']) ? route($item['route']) : route('modules.show', $key),
                'active' => isset($item['route']) ? request()->routeIs(str_replace('.index', '.*', $item['route'])) || request()->routeIs($item['route']) : request()->is("modulos/{$key}"),
            ])->values()->all(),
        ];
    @endphp
    <div class="min-h-screen lg:grid lg:grid-cols-[17rem_1fr]">
        <aside class="border-b border-[#e1e6e0] bg-white lg:min-h-screen lg:border-b-0 lg:border-r">
            <div class="flex items-center justify-between px-5 py-5 lg:block">
                <a href="{{ route('dashboard') }}" class="block">
                    <x-trebbia-logo class="w-44 sm:w-48" />
                    <span class="mt-1 hidden text-sm text-[#64716d] lg:block">{{ $activeBusiness->name ?? 'Workspace' }}</span>
                </a>
                <form method="POST" action="{{ route('logout') }}" class="lg:hidden">
                    @csrf
                    <button class="text-sm font-semibold text-[#245f57]">Salir</button>
                </form>
            </div>
            <nav class="flex gap-2 overflow-x-auto px-4 pb-4 lg:block lg:space-y-1 lg:overflow-visible">
                @foreach ($nav as $item)
                    <a href="{{ $item['href'] }}" class="flex min-h-10 items-center gap-3 whitespace-nowrap rounded-md px-3 py-2 text-sm font-semibold {{ $item['active'] ? 'bg-[#e7f1ed] text-[#245f57]' : 'text-[#53615d] hover:bg-[#f1f4f1] hover:text-[#18211f]' }}">
                        <x-icon :name="$item['icon']" class="size-4 shrink-0" />
                        {{ $item['label'] }}
                    </a>
                @endforeach
            </nav>
            <div class="mt-auto hidden p-4 lg:block">
                <div class="rounded-md border border-[#e1e6e0] bg-[#f7faf8] p-4">
                    <p class="text-sm font-bold">Rol activo</p>
                    <p class="mt-1 text-sm text-[#64716d]">Owner con permisos extensibles.</p>
                </div>
                <form method="POST" action="{{ route('logout') }}" class="mt-4">
                    @csrf
                    <button class="w-full rounded-md border border-[#d7ddd7] px-3 py-2 text-sm font-bold text-[#245f57] hover:bg-[#edf2ef]">Cerrar sesion</button>
                </form>
            </div>
        </aside>
        <main class="min-w-0">
            <header class="border-b border-[#e1e6e0] bg-white px-5 py-5 sm:px-8">
                <div class="flex flex-wrap items-center justify-between gap-3">
                    <div class="min-w-0 flex-1">
                        <p class="text-sm font-semibold text-[#64716d]">@yield('eyebrow', 'Panel')</p>
                        <h1 class="text-2xl font-bold">@yield('page-title', 'Inicio')</h1>
                    </div>
                    @if (($activeBusiness ?? null)?->status === 'onboarding')
                        <a href="{{ route('onboarding.show', 'negocio') }}" class="trebbia-button trebbia-button-secondary">Completar onboarding</a>
                    @endif
                    @if (isset($activeBusiness, $activeSubscription) && $activeSubscription->hasOperationalAccess())
                        @php($unreadNotices = \App\Models\BookingNotification::inbox($activeBusiness, auth()->user())->whereNull('read_at')->count())
                        <a class="trebbia-icon-button relative shrink-0" href="{{ route('booking-notifications.index') }}"
                            title="Notificaciones" aria-label="Notificaciones ({{ $unreadNotices }} sin leer)">
                            <x-icon name="bell" class="size-5" />
                            @if ($unreadNotices)
                                <span aria-hidden="true" class="absolute -right-2 -top-2 min-w-5 rounded-full bg-[#245f57] px-1 text-center text-xs font-bold text-white">{{ $unreadNotices > 99 ? '99+' : $unreadNotices }}</span>
                            @endif
                        </a>
                    @endif
                </div>
            </header>
            <section class="px-5 py-6 sm:px-8">
                @if (session('status'))
                    <div class="mb-5 rounded-md border border-[#cfe4da] bg-[#edf7f4] px-4 py-3 text-sm font-semibold text-[#245f57]">{{ session('status') }}</div>
                @endif
                @if (($activeSubscription ?? null)?->isTrialing())
                    <div class="mb-5 rounded-md border border-[#cfe4da] bg-[#f2faf7] px-4 py-3 text-sm text-[#245f57]">
                        <span class="font-bold">Periodo de prueba:</span>
                        te quedan {{ $activeSubscription->trialDaysRemaining() }} dia(s). Al terminar, selecciona una membresia paga para continuar operando.
                    </div>
                @elseif (($activeSubscription ?? null)?->isExpired())
                    <div class="mb-5 rounded-md border border-[#f0c9c4] bg-[#fff4f2] px-4 py-3 text-sm text-[#8a3027]">
                        <span class="font-bold">Acceso operativo pausado:</span>
                        selecciona una membresia para continuar utilizando TREBBIA.
                    </div>
                @endif
                @yield('content')
            </section>
        </main>
    </div>
</body>
</html>
