<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $title }} | {{ $business->name }}</title>
    <link rel="preconnect" href="https://fonts.bunny.net">
    <link href="https://fonts.bunny.net/css?family=instrument-sans:400,500,600,700" rel="stylesheet">
    @if (file_exists(public_path('build/manifest.json')) || file_exists(public_path('hot')))
        @vite(['resources/css/app.css', 'resources/js/app.js'])
    @endif
</head>
<body class="min-h-screen bg-[#f6f7f4] font-sans text-[#18211f] antialiased">
    @php
        $toneClass = $tone === 'warning'
            ? 'border-[#f0c9c4] bg-[#fff4f2] text-[#8a3027]'
            : 'border-[#b9dfd5] bg-[#edf8f5] text-[#245f57]';
    @endphp

    <main class="mx-auto flex min-h-screen max-w-3xl items-center px-5 py-8 sm:px-8">
        <section class="trebbia-card w-full p-8">
            <p class="text-sm font-bold text-[#245f57]">{{ $business->name }}</p>
            <h1 class="mt-3 text-3xl font-bold">{{ $title }}</h1>
            <div class="mt-5 rounded-md border p-4 text-sm leading-6 {{ $toneClass }}">
                {{ $message }}
            </div>

            <div class="mt-6 flex flex-col gap-3 sm:flex-row">
                <a class="trebbia-button" href="{{ route('public-booking.show', $business->slug) }}">Crear nueva reserva</a>
                <a class="trebbia-button trebbia-button-secondary" href="{{ route('home') }}">Volver</a>
            </div>
        </section>
    </main>
</body>
</html>
