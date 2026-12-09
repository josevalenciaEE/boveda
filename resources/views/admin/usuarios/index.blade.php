@extends('layouts.app', ['page' => 'resources/js/pages/admin.js'])
@section('title', 'Usuarios')

@php
    $estados = ['invited' => 'Invitado', 'active' => 'Activo', 'suspended' => 'Suspendido'];
@endphp

@section('content')
<section id="admin-usuarios">
    @if (session('ok'))
        <p class="flash ok" role="status">{{ session('ok') }}</p>
    @endif
    @error('general')
        <p class="flash error" role="alert">{{ $message }}</p>
    @enderror

    <form class="card invite" method="POST" action="{{ route('admin.usuarios.store') }}">
        @csrf
        <h2>Invitar usuario</h2>
        <p class="muted small">Se enviará un correo para que defina su contraseña maestra y vincule Google Authenticator. Nadie más conocerá su contraseña.</p>
        <div class="grid-3">
            <label class="field">
                <span>Nombre completo</span>
                <input type="text" name="name" value="{{ old('name') }}" maxlength="120" required>
                @error('name') <small class="error">{{ $message }}</small> @enderror
            </label>
            <label class="field">
                <span>Correo</span>
                <input type="email" name="email" value="{{ old('email') }}" required>
                @error('email') <small class="error">{{ $message }}</small> @enderror
            </label>
            <div class="field end">
                <label class="check"><input type="checkbox" name="is_admin" value="1" @checked(old('is_admin'))><span>Administrador</span></label>
                <button class="btn" type="submit"><svg class="i"><use href="#i-plus"/></svg>Enviar invitación</button>
            </div>
        </div>
    </form>

    @if ($calendarRequests->isNotEmpty())
        <div class="card" id="solicitudes">
            <h2>Solicitudes para invitar a una agenda ({{ $calendarRequests->count() }})</h2>
            <p class="muted small">Personas sin cuenta con quienes un usuario quiere compartir su agenda. Al aprobar se crea la cuenta y se envía el correo de activación.</p>
            <div class="table-wrap">
                <table class="users">
                    <thead><tr><th>Invitado</th><th>Correo</th><th>Solicitado por</th><th>Permiso</th><th>Fecha</th><th><span class="sr">Acciones</span></th></tr></thead>
                    <tbody>
                    @foreach ($calendarRequests as $r)
                        <tr>
                            <td data-label="Invitado">{{ $r->name }}</td>
                            <td data-label="Correo">{{ $r->email }}</td>
                            <td data-label="Solicitado por">{{ $r->requester?->name ?? '—' }}</td>
                            <td data-label="Permiso">{{ $r->permission === 'edit' ? 'Ver y editar' : 'Solo ver' }}</td>
                            <td data-label="Fecha">{{ $r->created_at->timezone(config('boveda.zona_horaria'))->format('d-m-Y H:i') }}</td>
                            <td class="actions">
                                <form method="POST" action="{{ route('admin.solicitudes.aprobar', $r) }}" data-confirm="¿Crear la cuenta de {{ $r->name }} y enviarle la invitación?">@csrf<button class="btn small">Aprobar</button></form>
                                <form method="POST" action="{{ route('admin.solicitudes.rechazar', $r) }}" data-confirm="¿Rechazar la invitación de {{ $r->name }}?">@csrf<button class="btn small secondary">Rechazar</button></form>
                            </td>
                        </tr>
                    @endforeach
                    </tbody>
                </table>
            </div>
        </div>
    @endif

    <div class="card">
        <h2>Perfiles ({{ $users->count() }})</h2>
        <div class="table-wrap">
            <table class="users">
                <thead>
                    <tr><th>Nombre</th><th>Correo</th><th>Rol</th><th>Estado</th><th>Productos</th><th>Último ingreso</th><th><span class="sr">Acciones</span></th></tr>
                </thead>
                <tbody>
                @foreach ($users as $u)
                    <tr>
                        <td data-label="Nombre">{{ $u->name }} @if ($u->id === auth()->id())<span class="badge">tú</span>@endif</td>
                        <td data-label="Correo">{{ $u->email }}</td>
                        <td data-label="Rol">{{ $u->is_admin ? 'Administrador' : 'Usuario' }}</td>
                        <td data-label="Estado"><span class="status-pill {{ $u->status }}">{{ $estados[$u->status] ?? $u->status }}</span></td>
                        <td data-label="Productos">{{ $u->owned_items_count }}</td>
                        <td data-label="Último ingreso">{{ $u->last_login_at?->timezone(config('boveda.zona_horaria'))->format('d-m-Y H:i') ?? '—' }}</td>
                        <td class="actions">
                            <a class="btn small secondary" href="{{ route('admin.usuarios.edit', $u) }}">Editar</a>
                            @if ($u->status === 'invited')
                                <form method="POST" action="{{ route('admin.usuarios.resend', $u) }}">@csrf<button class="btn small secondary">Reenviar invitación</button></form>
                            @elseif ($u->status === 'active' && $u->id !== auth()->id())
                                <form method="POST" action="{{ route('admin.usuarios.suspend', $u) }}" data-confirm="¿Suspender a {{ $u->name }}? No podrá ingresar hasta que lo reactives.">@csrf<button class="btn small secondary">Suspender</button></form>
                            @elseif ($u->status === 'suspended')
                                <form method="POST" action="{{ route('admin.usuarios.reactivate', $u) }}">@csrf<button class="btn small secondary">Reactivar</button></form>
                            @endif
                            @if ($u->id !== auth()->id())
                                <form method="POST" action="{{ route('admin.usuarios.destroy', $u) }}" data-confirm="¿Eliminar definitivamente la cuenta de {{ $u->name }}? Se borrarán sus {{ $u->owned_items_count }} producto(s) y dejarán de estar disponibles para quienes los tenían compartidos. Esta acción no se puede deshacer.">
                                    @csrf @method('DELETE')
                                    <button class="btn small danger">Eliminar</button>
                                </form>
                            @endif
                        </td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        </div>
    </div>
</section>
@endsection
