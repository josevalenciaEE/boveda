@extends('layouts.app', ['page' => 'resources/js/pages/admin.js'])
@section('title', 'Editar perfil')

@section('content')
<form class="card" method="POST" action="{{ route('admin.usuarios.update', $u) }}">
    @csrf @method('PUT')
    <h2>{{ $u->name }}</h2>
    <p class="muted small">Puedes cambiar nombre, correo y rol. La contraseña maestra y los productos de cada persona no son visibles para el administrador.</p>

    <label class="field">
        <span>Nombre completo</span>
        <input type="text" name="name" value="{{ old('name', $u->name) }}" maxlength="120" required>
        @error('name') <small class="error">{{ $message }}</small> @enderror
    </label>
    <label class="field">
        <span>Correo</span>
        <input type="email" name="email" value="{{ old('email', $u->email) }}" required>
        <small>Es el correo con que ingresa y donde recibe alertas de seguridad.</small>
        @error('email') <small class="error">{{ $message }}</small> @enderror
    </label>
    <label class="check">
        <input type="checkbox" name="is_admin" value="1" @checked(old('is_admin', $u->is_admin))>
        <span>Administrador (puede gestionar perfiles y recibe las solicitudes de recuperación asistida)</span>
    </label>
    @error('is_admin') <p class="error small">{{ $message }}</p> @enderror

    <div class="row">
        <button class="btn" type="submit">Guardar cambios</button>
        <a class="btn secondary" href="{{ route('admin.usuarios') }}">Cancelar</a>
    </div>
</form>
@endsection
