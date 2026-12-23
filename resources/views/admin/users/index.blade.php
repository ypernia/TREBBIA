@extends('layouts.admin')

@section('title', 'Usuarios | TREBBIA ADMIN')
@section('page-title', 'Usuarios')

@section('content')
    @include('partials.errors')
    <details class="trebbia-card mb-5 p-4" @if($errors->has('name') || $errors->has('email')) open @endif>
        <summary class="cursor-pointer font-bold">Crear cliente con prueba</summary>
        <form method="POST" action="{{ route('admin.users.store') }}" class="mt-4 grid gap-3 md:grid-cols-2">
            @csrf
            <label>Nombre <input class="trebbia-input" name="name" value="{{ old('name') }}" maxlength="120" required></label>
            <label>Correo <input class="trebbia-input" name="email" type="email" value="{{ old('email') }}" maxlength="180" required></label>
            <p class="text-sm md:col-span-2">El cliente recibe un enlace para activar su cuenta. La prueba empieza al crear su negocio.</p>
            <button class="trebbia-button justify-self-start">Crear cuenta y enviar invitación</button>
        </form>
    </details>
    <form method="GET" class="mb-5 flex gap-3">
        <input class="trebbia-input max-w-md" name="q" value="{{ $search }}" placeholder="Buscar usuario o correo">
        <button class="trebbia-button">Buscar</button>
    </form>

    <section class="trebbia-card overflow-hidden">
        <div class="overflow-x-auto">
            <table class="w-full min-w-[44rem] text-left text-sm">
                <thead class="bg-[#f8fafc] text-xs font-bold uppercase tracking-[0.12em] text-[#64748b]">
                    <tr>
                        <th class="px-5 py-3">Usuario</th>
                        <th class="px-5 py-3">Nivel plataforma</th>
                        <th class="px-5 py-3">Businesses</th>
                        <th class="px-5 py-3">Creado</th>
                        <th class="px-5 py-3">Acceso</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-[#e7ebe7]">
                    @foreach ($users as $user)
                        <tr>
                            <td class="px-5 py-4">
                                <p class="font-bold">{{ $user->name }}</p>
                                <p class="text-[#64748b]">{{ $user->email }}</p>
                            </td>
                            <td class="px-5 py-4">{{ $user->isPlatformAdmin() ? 'Superadmin' : 'Cliente TREBBIA' }}</td>
                            <td class="px-5 py-4">{{ $user->businesses_count }}</td>
                            <td class="px-5 py-4">{{ $user->created_at->format('d/m/Y') }}</td>
                            <td class="px-5 py-4">
                                @if ($user->assisted_invite_key)
                                    <p>Pendiente de activación</p>
                                    <form method="POST" class="mt-2" action="{{ route('admin.users.invitation', $user) }}">
                                        @csrf
                                        <button class="trebbia-button trebbia-button-secondary">Reenviar invitación</button>
                                    </form>
                                @else
                                    Disponible
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </section>

    <div class="mt-5">{{ $users->links() }}</div>
@endsection
