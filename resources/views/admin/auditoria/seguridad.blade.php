@extends('layouts.app')
@section('title', 'Auditoría')

@php
    $tz = config('boveda.zona_horaria');
    $labels = [
        'login.fallido' => 'Accesos fallidos',
        'login.bloqueado' => 'Bloqueos de cuenta',
        'recuperacion.2fa_fallido' => '2FA fallido en recuperación',
        'perfil.contrasena_incorrecta' => 'Contraseña incorrecta en perfil',
        'acceso.denegado' => 'Accesos denegados',
        'enlace.invalido' => 'Enlaces inválidos',
        'csrf.invalido' => 'Tokens de seguridad inválidos',
        'limite.excedido' => 'Límites excedidos',
    ];
    $sevLabel = \App\Models\Incident::SEVERITIES;
@endphp

@section('content')
@include('admin.auditoria._tabs')

<p class="law-note">
    La Ley 21.719 exige informar a la Agencia de Protección de Datos Personales toda vulneración de las medidas de seguridad que genere un riesgo razonable para los titulares, y también a los titulares cuando se trate de datos sensibles, de menores de 14 años o sobre obligaciones financieras, bancarias o comerciales. Toda alerta debe evaluarse y, si corresponde, registrarse como incidente aunque no se notifique.
</p>

<dl class="kpis">
    @foreach ($labels as $event => $label)
        <div @class(['kpi', 'warn' => $day[$event] > 0 && in_array($event, ['login.bloqueado', 'acceso.denegado', 'recuperacion.2fa_fallido', 'limite.excedido'])])>
            <dt>{{ $label }}</dt>
            <dd>{{ $day[$event] }} <small>24 h · {{ $week[$event] }} en 7 días</small></dd>
        </div>
    @endforeach
</dl>

<section class="card">
    <h2>Alertas</h2>
    @if (empty($alerts))
        <p class="ok-state"><svg class="i"><use href="#i-check"/></svg>Sin alertas activas.</p>
    @else
        <div class="alerts">
            @foreach ($alerts as $a)
                <article class="alert {{ $a['severity'] }}">
                    <svg class="i"><use href="#i-alert"/></svg>
                    <div>
                        <h3>{{ $a['title'] }} <span class="badge">{{ $sevLabel[$a['severity']] ?? $a['severity'] }}</span></h3>
                        <p>{{ $a['detail'] }}</p>
                        <p><strong>Qué hacer:</strong> {{ $a['action'] }}</p>
                    </div>
                    @if ($a['canRegister'])
                        <a class="btn small secondary" href="{{ route('admin.auditoria.incidente.create', ['titulo' => $a['title'], 'detalle' => $a['detail'], 'nivel' => $a['severity'] === 'critica' ? 'critica' : $a['severity'], 'origen' => $a['key']]) }}">Registrar incidente</a>
                    @endif
                </article>
            @endforeach
        </div>
    @endif
</section>

<section class="card">
    <div class="row section-row">
        <h2>Incidentes de seguridad</h2>
        <span class="spacer"></span>
        <a class="btn small" href="{{ route('admin.auditoria.incidente.create') }}"><svg class="i"><use href="#i-plus"/></svg>Registrar incidente</a>
    </div>
    @if ($incidents->isEmpty())
        <p class="muted">No hay incidentes registrados.</p>
    @else
        <div class="table-wrap">
            <table class="log">
                <thead><tr><th>#</th><th>Detectado</th><th>Incidente</th><th>Nivel</th><th>Estado</th><th>Notificaciones</th><th></th></tr></thead>
                <tbody>
                @foreach ($incidents as $inc)
                    <tr>
                        <td data-label="#">{{ $inc->id }}</td>
                        <td class="when" data-label="Detectado">{{ $inc->detected_at->timezone($tz)->format('d-m-Y H:i') }}</td>
                        <td data-label="Incidente">{{ $inc->title }}</td>
                        <td data-label="Nivel"><span class="sev {{ $inc->severity }}"></span>{{ $sevLabel[$inc->severity] ?? $inc->severity }}</td>
                        <td data-label="Estado">{{ \App\Models\Incident::STATUSES[$inc->status] ?? $inc->status }}</td>
                        <td data-label="Notificaciones">
                            @if ($pending = $inc->pendingNotices())
                                <span class="danger-text">Pendiente: {{ implode(' y ', $pending) }}</span>
                            @elseif ($inc->requiresAgencyNotice())
                                Informado{{ $inc->agency_notified_at ? ' a la Agencia el '.$inc->agency_notified_at->timezone($tz)->format('d-m-Y') : '' }}
                            @else
                                <span class="muted">No requiere (sin riesgo razonable)</span>
                            @endif
                        </td>
                        <td><a class="btn small secondary" href="{{ route('admin.auditoria.incidente.edit', $inc) }}">Abrir</a></td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        </div>
    @endif
</section>

<div class="stat-grid">
    <section class="card">
        <h2>Orígenes con más señales (7 días)</h2>
        @if (empty($ips))
            <p class="muted">Sin registros.</p>
        @else
            <table class="log">
                <thead><tr><th>IP</th><th>Señales</th><th>Última</th></tr></thead>
                <tbody>
                @foreach ($ips as $row)
                    <tr>
                        <td data-label="IP"><a href="{{ route('admin.auditoria.bitacora', ['ip' => $row->ip_address, 'categoria' => 'seguridad']) }}">{{ $row->ip_address }}</a></td>
                        <td data-label="Señales">{{ $row->n }}</td>
                        <td class="when" data-label="Última">{{ \Illuminate\Support\Carbon::parse($row->last)->timezone($tz)->format('d-m H:i') }}</td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        @endif
    </section>

    <section class="card">
        <h2>Últimos eventos de seguridad</h2>
        @if ($events->isEmpty())
            <p class="muted">Sin eventos.</p>
        @else
            <table class="log">
                <tbody>
                @foreach ($events as $e)
                    <tr>
                        <td class="when" data-label="Fecha">{{ $e->created_at->timezone($tz)->format('d-m H:i') }}</td>
                        <td data-label="Evento"><span class="sev {{ \App\Support\AuditEvents::level($e->event) }}"></span>{{ \App\Support\AuditEvents::label($e->event) }}<small class="muted"> {{ $e->user_label ? explode(' <', $e->user_label)[0] : '' }}</small></td>
                        <td data-label="IP">{{ $e->ip_address }}</td>
                    </tr>
                @endforeach
                </tbody>
            </table>
            <p class="small"><a href="{{ route('admin.auditoria.bitacora', ['categoria' => 'seguridad']) }}">Ver todos en la bitácora</a></p>
        @endif
    </section>
</div>
@endsection
