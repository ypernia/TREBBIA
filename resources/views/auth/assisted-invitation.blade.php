@extends('layouts.auth')

@section('title', 'Activar cuenta | TREBBIA')

@section('content')
    <main class="mx-auto max-w-md px-5 py-10">
        <x-trebbia-logo class="w-56" />
        <section class="trebbia-card mt-6 space-y-4 p-5">
            <h1 class="text-2xl font-bold">Activa tu cuenta</h1>
            <p>Hola, {{ $user->name }}. Define tu contraseña para acceder a TREBBIA.</p>
            <p class="text-sm">Tendrás {{ $trialDays }} días gratis a partir de la creación de tu negocio.</p>
            @include('partials.errors')
            <form method="POST" action="{{ $acceptUrl }}" class="space-y-4">
                @csrf
                <label class="block">Contraseña
                    <input class="trebbia-input" type="password" name="password" required autocomplete="new-password">
                </label>
                <label class="block">Confirma tu contraseña
                    <input class="trebbia-input" type="password" name="password_confirmation" required autocomplete="new-password">
                </label>
                <label class="block"><input type="checkbox" name="accept_trial" value="1" required> Quiero iniciar la prueba gratuita cuando cree mi negocio.</label>
                <button class="trebbia-button w-full">Activar mi cuenta</button>
            </form>
        </section>
    </main>
@endsection
