@extends('layouts.app', ['page' => 'resources/js/pages/admin.js'])
@section('title', 'Asignar módulos')

@php
    $estados = ['invited' => 'Invitado', 'active' => 'Activo', 'suspended' => 'Suspendido'];
@endphp

@section('content')
<section id="admin-modulos">
    @if (session('ok'))
        <p class="flash ok" role="status">{{ session('ok') }}</p>
    @endif

    <div class="card">
        <h2>Qué ve cada persona</h2>
        <p class="muted">Marca los módulos que cada persona puede ver y usar. Al quitar un módulo, la sección desaparece de su menú y el servidor rechaza el acceso; sus datos no se borran y vuelven a estar disponibles si se lo asignas de nuevo.</p>
        <ul class="module-legend">
            @foreach ($modules as $key => $m)
                <li><strong>{{ $m['nombre'] }}</strong>@if ($m['admin']) <span class="badge">solo administradores</span>@endif <span class="muted small">— {{ $m['descripcion'] }}</span></li>
            @endforeach
            @if (isset($modules['ventas']))
                <li><strong>Rol en Ventas</strong> <span class="muted small">— <em>Vendedor</em> ve y gestiona sus propios prospectos. <em>Supervisor</em> (p. ej. gerencia) ve los de todos, crea prospectos para cualquiera y reasigna. El rol solo aplica si la casilla de Ventas está marcada.</span></li>
            @endif
            <li><strong>Mi perfil</strong> y <strong>Privacidad</strong> <span class="muted small">— siempre disponibles. Los administradores siempre ven "Asignar módulos".</span></li>
        </ul>
    </div>

    <form class="card" method="POST" action="{{ route('admin.modulos.update') }}">
        @csrf @method('PUT')
        <div class="table-wrap">
            <table class="users modules-table">
                <thead>
                    <tr>
                        <th scope="col">Persona</th>
                        @foreach ($modules as $key => $m)
                            <th scope="col" class="c-mod">{{ $m['nombre'] }}</th>
                        @endforeach
                    </tr>
                </thead>
                <tbody>
                @foreach ($users as $u)
                    @php($assigned = $u->moduleKeys())
                    <tr>
                        <td data-label="Persona">
                            <strong>{{ $u->name }}</strong> @if ($u->id === auth()->id())<span class="badge">tú</span>@endif
                            <br><span class="muted small">{{ $u->is_admin ? 'Administrador' : 'Usuario' }} · {{ $estados[$u->status] ?? $u->status }}</span>
                            {{-- asegura que la fila se envíe aunque se desmarque todo --}}
                            <input type="hidden" name="modulos[{{ $u->id }}][]" value="">
                        </td>
                        @foreach ($modules as $key => $m)
                            @php($allowed = ! $m['admin'] || $u->is_admin)
                            <td class="c-mod" data-label="{{ $m['nombre'] }}">
                                <label class="check mod-check" @if (! $allowed) title="Requiere rol Administrador (se cambia en Usuarios → Editar)" @endif>
                                    <input type="checkbox" name="modulos[{{ $u->id }}][]" value="{{ $key }}" @checked(in_array($key, $assigned, true)) @disabled(! $allowed)
                                        aria-label="{{ $m['nombre'] }} para {{ $u->name }}">
                                    <span class="sr">{{ $m['nombre'] }}</span>
                                </label>
                                @if ($key === 'ventas')
                                    <label class="sales-role">
                                        <span class="sr">Rol en Ventas de {{ $u->name }}</span>
                                        <select name="ventas_rol[{{ $u->id }}]">
                                            <option value="vendedor" @selected($u->sales_role !== 'supervisor')>Vendedor</option>
                                            <option value="supervisor" @selected($u->sales_role === 'supervisor')>Supervisor</option>
                                        </select>
                                    </label>
                                @endif
                            </td>
                        @endforeach
                    </tr>
                @endforeach
                </tbody>
            </table>
        </div>
        <div class="row">
            <button class="btn" type="submit"><svg class="i"><use href="#i-check"/></svg>Guardar cambios</button>
            <span class="muted small">Los cambios se aplican en la siguiente página que abra cada persona.</span>
        </div>
    </form>
</section>
@endsection
