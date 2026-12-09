@extends('layouts.app')
@section('title', 'Auditoría')

@php
    $tz = config('boveda.zona_horaria');
    $users = $activity['users'];
    $max = max(1, collect($daily)->map(fn ($d) => $d['ok'] + $d['bad'])->max());
    $okChecks = collect($checks)->where('ok', true)->count();
    $w = 560; $h = 150; $pad = 20; $n = count($daily); $bw = ($w - $pad) / max(1, $n);
@endphp

@section('content')
@include('admin.auditoria._tabs')

<dl class="kpis">
    <div class="kpi"><dt>Usuarios activos</dt><dd>{{ $users['active'] ?? 0 }} <small>de {{ array_sum($users) }}</small></dd></div>
    <div class="kpi"><dt>Productos guardados</dt><dd>{{ $activity['items'] }} <small>{{ $activity['shares'] }} compartidos</small></dd></div>
    <div class="kpi"><dt>Inicios de sesión (30 días)</dt><dd>{{ $activity['logins30'] }} <small>{{ $activity['active30'] }} personas</small></dd></div>
    <div @class(['kpi', 'warn' => $activity['failed30'] > 0])><dt>Intentos fallidos (30 días)</dt><dd>{{ $activity['failed30'] }}</dd></div>
    <div @class(['kpi', 'warn' => $okChecks < count($checks)])><dt>Controles en regla</dt><dd>{{ $okChecks }} <small>de {{ count($checks) }}</small></dd></div>
</dl>

<div class="stat-grid">
    <section class="card">
        <h2>Actividad de acceso (14 días)</h2>
        <svg class="chart" viewBox="0 0 {{ $w }} {{ $h + 24 }}" role="img" aria-label="Inicios de sesión exitosos y fallidos por día">
            <line class="axis" x1="{{ $pad }}" y1="{{ $h }}" x2="{{ $w }}" y2="{{ $h }}"/>
            @foreach ($daily as $day => $v)
                @php
                    $x = $pad + $loop->index * $bw + 3;
                    $hOk = round($v['ok'] / $max * ($h - 10), 1);
                    $hBad = round($v['bad'] / $max * ($h - 10), 1);
                @endphp
                <rect class="bar-ok" x="{{ $x }}" y="{{ $h - $hOk - $hBad }}" width="{{ max(2, $bw - 6) }}" height="{{ $hOk }}" rx="2"><title>{{ \Illuminate\Support\Carbon::parse($day)->format('d-m') }}: {{ $v['ok'] }} exitosos</title></rect>
                <rect class="bar-bad" x="{{ $x }}" y="{{ $h - $hBad }}" width="{{ max(2, $bw - 6) }}" height="{{ $hBad }}" rx="2"><title>{{ \Illuminate\Support\Carbon::parse($day)->format('d-m') }}: {{ $v['bad'] }} fallidos</title></rect>
                @if ($loop->index % 2 === 0)
                    <text x="{{ $x + ($bw - 6) / 2 }}" y="{{ $h + 16 }}" text-anchor="middle">{{ \Illuminate\Support\Carbon::parse($day)->format('d/m') }}</text>
                @endif
            @endforeach
            <text x="0" y="12">{{ $max }}</text>
        </svg>
        <p class="legend"><span>Exitosos</span><span class="bad">Fallidos</span></p>
    </section>

    <section class="card">
        <h2>Controles para auditoría</h2>
        <ul class="checks">
            @foreach ($checks as $c)
                <li @class(['ok' => $c['ok'], 'bad' => ! $c['ok']])>
                    <svg class="i"><use href="{{ $c['ok'] ? '#i-check' : '#i-alert' }}"/></svg>
                    <span>{{ $c['title'] }} @unless ($c['ok'])<small>{{ $c['hint'] }}</small>@endunless</span>
                </li>
            @endforeach
        </ul>
    </section>

    <section class="card">
        <h2>Servidor</h2>
        <dl class="kv">
            <dt>Versión de PHP</dt><dd>{{ $server['php'] }} ({{ $server['sapi'] }})</dd>
            <dt>Versión de Laravel</dt><dd>{{ $server['laravel'] }}</dd>
            <dt>Servidor web</dt><dd>{{ $server['software'] }} · {{ $server['os'] }}</dd>
            <dt>Límite de memoria</dt><dd>{{ $server['memory_limit'] }} <small class="muted">(uso máx. de esta página: {{ $server['memory_peak'] }})</small></dd>
            <dt>Tiempo máximo por solicitud</dt><dd>{{ $server['max_execution_time'] }}</dd>
            <dt>Subida máx. / POST máx.</dt><dd>{{ $server['upload_max'] }} / {{ $server['post_max'] }}</dd>
            <dt>OPcache</dt><dd>{{ $server['opcache'] }}</dd>
            <dt>Hora del servidor</dt><dd>{{ $server['server_time'] }}</dd>
            <dt>Espacio en disco</dt>
            <dd>
                {{ $server['disk_free'] }} libres de {{ $server['disk_total'] }}
                @if ($server['disk_used_pct'] !== null)
                    <div class="meter" aria-hidden="true"><svg viewBox="0 0 100 2" preserveAspectRatio="none"><rect width="{{ $server['disk_used_pct'] }}" height="2" class="{{ $server['disk_used_pct'] > 90 ? 'bar-bad' : 'bar-ok' }}"/></svg></div>
                    <small class="muted">{{ $server['disk_used_pct'] }}% usado</small>
                @endif
            </dd>
            <dt>Extensiones</dt>
            <dd>@foreach ($server['extensions'] as $ext => $on)<span @class(['badge', 'brand' => $on])>{{ $ext }}{{ $on ? '' : ' ✕' }}</span> @endforeach</dd>
        </dl>
    </section>

    <section class="card">
        <h2>Aplicación</h2>
        <dl class="kv">
            <dt>Entorno</dt><dd>{{ $app['env'] }}{{ $app['debug'] ? ' · depuración activa' : '' }}</dd>
            <dt>Dirección</dt><dd>{{ $app['url'] }}</dd>
            <dt>Base de datos</dt><dd>{{ $app['db_driver'] }} {{ $app['db_version'] }} · {{ $app['db_size'] }}</dd>
            <dt>Sesiones</dt><dd>{{ $app['session'] }}</dd>
            <dt>Cifrado de contraseñas maestras</dt><dd>{{ $app['kdf'] }}</dd>
            <dt>Correo</dt><dd>{{ $app['mail'] }}</dd>
            <dt>Cola de correos</dt><dd>{{ $app['queue'] }} · {{ $app['jobs_pending'] ?? 0 }} en espera · {{ $app['jobs_failed'] ?? 0 }} fallidos</dd>
            <dt>Última limpieza de datos</dt><dd>{{ $app['last_prune'] ? \Illuminate\Support\Carbon::parse($app['last_prune'])->timezone($tz)->format('d-m-Y H:i') : 'Nunca' }}</dd>
            <dt>Conservación de la bitácora</dt><dd>{{ $app['retention'] }}</dd>
            <dt>Registros de errores</dt><dd>{{ $app['logs_size'] }}</dd>
        </dl>
    </section>

    <section class="card">
        <h2>Personas y datos</h2>
        <dl class="kv">
            <dt>Cuentas activas</dt><dd>{{ $users['active'] ?? 0 }}</dd>
            <dt>Invitaciones sin activar</dt><dd>{{ $users['invited'] ?? 0 }} <small class="muted">({{ $activity['pending_invites'] }} vigentes, {{ $activity['expired_invites'] }} vencidas)</small></dd>
            <dt>Cuentas suspendidas</dt><dd>{{ $users['suspended'] ?? 0 }}</dd>
            <dt>Administradores activos</dt><dd>{{ $activity['admins'] }}</dd>
            <dt>Sin ingresar en 90 días</dt><dd>{{ $activity['inactive90'] }}</dd>
            <dt>Eventos en bitácora</dt><dd>{{ number_format($activity['audit_rows'], 0, ',', '.') }}</dd>
            <dt>Evento más antiguo</dt><dd>{{ $activity['audit_oldest'] ? \Illuminate\Support\Carbon::parse($activity['audit_oldest'])->timezone($tz)->format('d-m-Y') : '—' }}</dd>
            <dt>Incidentes abiertos</dt><dd>{{ $activity['incidents_open'] }}</dd>
        </dl>
    </section>
</div>
@endsection
