@extends('layouts.app')
@section('title', 'Auditoría')

@php
    $tz = config('boveda.zona_horaria');
    $levels = ['baja' => 'Informativo', 'media' => 'Atención', 'alta' => 'Crítico'];
@endphp

@section('content')
@include('admin.auditoria._tabs')

<form class="card filters-card" method="GET" action="{{ route('admin.auditoria.bitacora') }}">
    <div class="filters">
        <label class="field"><span>Desde</span><input type="date" name="desde" value="{{ $f['desde'] ?? '' }}"></label>
        <label class="field"><span>Hasta</span><input type="date" name="hasta" value="{{ $f['hasta'] ?? '' }}"></label>
        <label class="field"><span>Persona</span>
            <select name="usuario">
                <option value="">Todas</option>
                @foreach ($users as $u)
                    <option value="{{ $u->id }}" @selected(($f['usuario'] ?? '') == $u->id)>{{ $u->name }}</option>
                @endforeach
            </select>
        </label>
        <label class="field"><span>Categoría</span>
            <select name="categoria">
                <option value="">Todas</option>
                @foreach ($categories as $key => $label)
                    <option value="{{ $key }}" @selected(($f['categoria'] ?? '') === $key)>{{ $label }}</option>
                @endforeach
            </select>
        </label>
        <label class="field"><span>Acción</span>
            <select name="evento">
                <option value="">Todas</option>
                @foreach ($events as $key => $e)
                    <option value="{{ $key }}" @selected(($f['evento'] ?? '') === $key)>{{ $e[0] }}</option>
                @endforeach
            </select>
        </label>
        <label class="field"><span>IP</span><input type="text" name="ip" value="{{ $f['ip'] ?? '' }}" inputmode="decimal" placeholder="Ej. 190.20."></label>
    </div>
    <div class="row">
        <button class="btn" type="submit">Filtrar</button>
        <a class="btn secondary" href="{{ route('admin.auditoria.bitacora') }}">Limpiar</a>
        <a class="btn secondary" href="{{ route('admin.auditoria.exportar', request()->query()) }}"><svg class="i"><use href="#i-download"/></svg>Exportar CSV</a>
    </div>
</form>

<div class="card">
    @if ($logs->isEmpty())
        <p class="muted">No hay eventos con estos filtros.</p>
    @else
        <div class="table-wrap">
            <table class="log">
                <thead>
                    <tr><th>Fecha</th><th>Acción</th><th>Usuario</th><th>Registro</th><th>Origen</th></tr>
                </thead>
                <tbody>
                @foreach ($logs as $log)
                    @php($level = \App\Support\AuditEvents::level($log->event))
                    <tr>
                        <td class="when" data-label="Fecha">{{ $log->created_at->timezone($tz)->format('d-m-Y H:i:s') }}</td>
                        <td data-label="Acción">
                            <span class="sev {{ $level }}" title="{{ $levels[$level] ?? '' }}"></span>{{ \App\Support\AuditEvents::label($log->event) }}
                            <small class="muted">{{ $categories[\App\Support\AuditEvents::category($log->event)] ?? 'Sistema' }}</small>
                        </td>
                        <td class="who" data-label="Usuario">
                            {{ $log->user_label ? explode(' <', $log->user_label)[0] : '—' }}
                            @if ($log->actor_label)<small>por {{ explode(' <', $log->actor_label)[0] }}</small>@endif
                        </td>
                        <td data-label="Registro">{{ $descriptions[$log->id] ?? '—' }}</td>
                        <td class="where" data-label="Origen">{{ $log->ip_address ?? '—' }}<small>{{ \App\Support\AuditEvents::device($log->user_agent) }}</small></td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        </div>
        <div class="pager">
            <span class="muted small">Página {{ $logs->currentPage() }} · 50 eventos por página · se conservan {{ config('boveda.audit_retention_days') }} días</span>
            <span class="row">
                @if ($logs->previousPageUrl())<a class="btn small secondary" href="{{ $logs->previousPageUrl() }}">Más recientes</a>@endif
                @if ($logs->nextPageUrl())<a class="btn small secondary" href="{{ $logs->nextPageUrl() }}">Más antiguos</a>@endif
            </span>
        </div>
    @endif
</div>
@endsection
