@extends('layouts.app', ['page' => 'resources/js/pages/mercado.js'])
@section('title', 'Mercado Público · Sincronización')

@php
    $pct = $limite > 0 ? min(100, round($usadaHoy / $limite * 100)) : 0;
    $tz = config('mercado_publico.zona_horaria');
@endphp

@section('content')
<section class="mp">
    @include('mercado._tabs')

    @unless ($tieneTicket)
        <p class="flash error" role="alert">Falta el ticket de la API. Agrega <code>CHILECOMPRA_TICKET=...</code> al <code>.env</code> del servidor y ejecuta <code>php artisan config:cache</code>.</p>
    @endunless

    <dl class="kpis">
        <div class="kpi"><dt>Licitaciones en la base</dt><dd>{{ number_format($totalLicitaciones, 0, ',', '.') }}</dd></div>
        <div class="kpi"><dt>Días sincronizados</dt><dd>{{ $diasCubiertos }} <small>{{ $primerDia ? 'desde '.\Illuminate\Support\Carbon::parse($primerDia)->format('d/m/Y') : '' }}</small></dd></div>
        <div @class(['kpi', 'warn' => $limite - $usadaHoy < $margen])><dt>Cuota de la API hoy</dt><dd>{{ number_format($usadaHoy, 0, ',', '.') }} <small>de {{ number_format($limite, 0, ',', '.') }}</small></dd></div>
        <div class="kpi"><dt>Históricos en cola</dt><dd>{{ $solicitudes->count() }}</dd></div>
    </dl>

    <div class="stat-grid">
        <section class="card">
            <h2>Cuota diaria</h2>
            <div class="meter" aria-hidden="true"><svg viewBox="0 0 100 2" preserveAspectRatio="none"><rect width="{{ $pct }}" height="2" class="{{ $pct > 85 ? 'bar-bad' : 'bar-ok' }}"/></svg></div>
            <p class="muted small">{{ $pct }} % usado hoy ({{ $hoy->format('d/m/Y') }}, hora de Chile). La API no informa cuánto queda: la bóveda cuenta cada llamada. Los históricos solo usan lo que sobra después de reservar {{ number_format($margen, 0, ',', '.') }} consultas para la sincronización diaria.</p>
            <table class="mp-rank"><tbody>
                @forelse ($cuota7 as $c)
                    <tr><td>{{ $c->fecha->format('d/m/Y') }}</td><td class="num">{{ number_format($c->consultas_usadas, 0, ',', '.') }}</td></tr>
                @empty
                    <tr><td class="muted">Sin llamadas en los últimos 7 días.</td></tr>
                @endforelse
            </tbody></table>
        </section>

        <section class="card">
            <h2>Últimos días sincronizados</h2>
            <table class="mp-rank"><tbody>
                @forelse ($ultimosDias as $d)
                    <tr><td>{{ $d->fecha->format('d/m/Y') }}</td><td class="num">{{ $d->cantidad_licitaciones }} licitaciones</td><td class="muted small">{{ $d->sincronizado_at?->timezone($tz)->format('d/m H:i') }}</td></tr>
                @empty
                    <tr><td class="muted">Todavía no hay días sincronizados.</td></tr>
                @endforelse
            </tbody></table>
            <form method="POST" action="{{ route('admin.mercado.sincronizar') }}" class="row" data-confirm="¿Sincronizar las licitaciones de hoy? Usa alrededor de mil consultas de la cuota diaria.">
                @csrf
                <button class="btn" type="submit" @disabled(! $tieneTicket)><svg class="i"><use href="#i-download"/></svg>Sincronizar hoy</button>
                @if ($marca)
                    <span class="muted small">Pendiente: pedida por {{ $marca['por'] }} el {{ \Illuminate\Support\Carbon::parse($marca['en'])->timezone($tz)->format('d/m H:i') }}.</span>
                @endif
            </form>
        </section>

        <section class="card">
            <h2>Búsquedas históricas en cola</h2>
            <table class="mp-rank"><tbody>
                @forelse ($solicitudes as $s)
                    <tr>
                        <td>{{ $s->user?->name ?? 'Cuenta eliminada' }}<br><span class="muted small">{{ $s->fecha_desde->format('d/m/Y') }} – {{ $s->fecha_hasta->format('d/m/Y') }}</span></td>
                        <td class="num">{{ $s->dias_completados }}/{{ $s->dias_totales }} días</td>
                    </tr>
                @empty
                    <tr><td class="muted">No hay solicitudes pendientes.</td></tr>
                @endforelse
            </tbody></table>
        </section>
    </div>
</section>
@endsection
