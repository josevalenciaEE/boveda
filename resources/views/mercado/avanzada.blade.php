@extends('layouts.app', ['page' => 'resources/js/pages/mercado.js'])
@section('title', 'Análisis de mercado')

@php
    $f = fn ($k) => $filtros[$k] ?? '';
    $peso = fn ($v) => $v !== null ? '$'.number_format($v, 0, ',', '.') : '—';
    $tiposCompra = ['L1' => 'Licitación pública < 100 UTM', 'LE' => 'Licitación pública 100–1.000 UTM', 'LP' => 'Licitación pública > 1.000 UTM', 'LS' => 'Servicios personales especializados', 'CO' => 'Convenio marco'];
    $pestanas = ['basicas' => 'Básicas', 'territoriales' => 'Territoriales', 'compradores' => 'Compradores', 'competitivas' => 'Competitivas'];
@endphp

@section('content')
<section class="mp">
    @include('mercado._tabs')
    @include('mercado._pregunta')

    @if ($solicitudPendiente && $solicitudPendiente->estado !== 'completado')
        <div class="note mp-pending" role="status">
            <strong>Completando información histórica…</strong>
            Rango: {{ $solicitudPendiente->fecha_desde->format('d/m/Y') }} – {{ $solicitudPendiente->fecha_hasta->format('d/m/Y') }}.
            Avance: {{ $solicitudPendiente->dias_completados }} de {{ $solicitudPendiente->dias_totales }} días.
            Te avisaremos por correo cuando esté completo; mientras tanto ves los resultados con la información disponible.
        </div>
    @endif

    <form class="card" method="GET" action="{{ route('mercado.avanzada') }}">
        <div class="filters mp-filters">
            <label class="field"><span>Producto o descripción</span><input type="text" name="producto" value="{{ $f('producto') }}" placeholder="Ej.: arroz"></label>
            <label class="field"><span>Comprador (nombre)</span><input type="text" name="comprador" value="{{ $f('comprador') }}"></label>
            <label class="field"><span>Tipo de comprador</span>
                <select name="tipo_comprador"><option value="">Todos</option>
                    @foreach ($tiposComprador as $t)<option value="{{ $t }}" @selected($f('tipo_comprador') === $t)>{{ $t }}</option>@endforeach
                </select>
            </label>
            <label class="field"><span>Región del comprador</span>
                <select name="region"><option value="">Todas</option>
                    @foreach ($regionesChile as $r)<option value="{{ $r }}" @selected($f('region') === $r)>{{ $r }}</option>@endforeach
                </select>
            </label>
            <label class="field"><span>Comuna</span><input type="text" name="comuna" value="{{ $f('comuna') }}"></label>
            <label class="field"><span>Categoría o rubro</span>
                <select name="categoria"><option value="">Todas</option>
                    @foreach ($categorias as $c)<option value="{{ $c }}" @selected($f('categoria') === $c)>{{ \Illuminate\Support\Str::limit($c, 45) }}</option>@endforeach
                </select>
            </label>
            <label class="field"><span>Proveedor adjudicado</span><input type="text" name="proveedor_nombre" value="{{ $f('proveedor_nombre') }}"></label>
            <label class="field"><span>RUT del proveedor</span><input type="text" name="proveedor_rut" value="{{ $f('proveedor_rut') }}" placeholder="77.278.150-4"></label>
            <label class="field"><span>Código del proceso</span><input type="text" name="codigo" value="{{ $f('codigo') }}"></label>
            <label class="field"><span>Estado</span>
                <select name="estado"><option value="">Todos</option>
                    @foreach ($estados as $cod => $nombre)<option value="{{ $cod }}" @selected((string) $f('estado') === (string) $cod)>{{ $nombre }}</option>@endforeach
                </select>
            </label>
            <label class="field"><span>Tipo de compra</span>
                <select name="tipo_compra"><option value="">Todos</option>
                    @foreach ($tiposCompra as $cod => $nombre)<option value="{{ $cod }}" @selected($f('tipo_compra') === $cod)>{{ $nombre }}</option>@endforeach
                </select>
            </label>
            <label class="field"><span>Precio unitario mín.</span><input type="number" min="0" name="precio_min" value="{{ $f('precio_min') }}"></label>
            <label class="field"><span>Precio unitario máx.</span><input type="number" min="0" name="precio_max" value="{{ $f('precio_max') }}"></label>
            <label class="field"><span>Monto adjudicado mín.</span><input type="number" min="0" name="monto_min" value="{{ $f('monto_min') }}"></label>
            <label class="field"><span>Monto adjudicado máx.</span><input type="number" min="0" name="monto_max" value="{{ $f('monto_max') }}"></label>
            <label class="field"><span>Publicación desde</span><input type="date" name="fecha_publicacion_desde" value="{{ $f('fecha_publicacion_desde') }}"></label>
            <label class="field"><span>Publicación hasta</span><input type="date" name="fecha_publicacion_hasta" value="{{ $f('fecha_publicacion_hasta') }}"></label>
            <label class="field"><span>Cierre desde</span><input type="date" name="fecha_cierre_desde" value="{{ $f('fecha_cierre_desde') }}"></label>
            <label class="field"><span>Cierre hasta</span><input type="date" name="fecha_cierre_hasta" value="{{ $f('fecha_cierre_hasta') }}"></label>
            <label class="field"><span>Adjudicación desde</span><input type="date" name="fecha_adjudicacion_desde" value="{{ $f('fecha_adjudicacion_desde') }}"></label>
            <label class="field"><span>Adjudicación hasta</span><input type="date" name="fecha_adjudicacion_hasta" value="{{ $f('fecha_adjudicacion_hasta') }}"></label>
        </div>
        <div class="row">
            <button class="btn" type="submit"><svg class="i"><use href="#i-chart"/></svg>Analizar</button>
            @if ($resultado)<a class="btn secondary" href="{{ route('mercado.avanzada') }}">Limpiar filtros</a>@endif
        </div>
    </form>

    @if ($resultado)
        <div id="resultados" data-resultados data-tab-inicial="{{ $tabInicial }}">
        @if ($resultado['basicas']['total_procesos'] === 0)
            <div class="card empty">
                <svg class="i"><use href="#i-search"/></svg>
                <h2>No hay procesos que calcen con estos filtros</h2>
                <p class="muted">Prueba con menos filtros o un término más general.</p>
            </div>
        @else
            <form class="card mp-save" method="POST" action="{{ route('mercado.guardar-busqueda-avanzada') }}">
                @csrf
                <div>
                    <h2>Guardar este análisis como alerta</h2>
                    <p class="muted small">Te avisamos por correo cuando aparezcan licitaciones nuevas con estos mismos filtros.</p>
                </div>
                @foreach (\App\Services\MercadoPublico\MercadoPublicoService::FILTROS_AVANZADOS as $campo)
                    @if (! empty($filtros[$campo]))
                        <input type="hidden" name="{{ $campo }}" value="{{ $filtros[$campo] }}">
                    @endif
                @endforeach
                <div class="mp-save-row">
                    <label class="field"><span>Nombre de la alerta</span><input type="text" name="nombre" maxlength="255" required placeholder="Ej.: Arroz Región Metropolitana"></label>
                    <label class="field">
                        <span>Revisar</span>
                        <select name="frecuencia">
                            <option value="diaria">Diariamente</option>
                            <option value="semanal" selected>Semanalmente</option>
                            <option value="mensual">Mensualmente</option>
                        </select>
                    </label>
                    <button class="btn" type="submit"><svg class="i"><use href="#i-mail"/></svg>Guardar alerta</button>
                </div>
            </form>

            <nav class="tabs mp-panel-tabs" aria-label="Secciones del análisis">
                @foreach ($pestanas as $clave => $nombre)
                    <a href="#tab-{{ $clave }}" data-tab="{{ $clave }}" @class(['active' => $tabInicial === $clave])>{{ $nombre }}</a>
                @endforeach
            </nav>

            {{-- BÁSICAS --}}
            <div class="mp-panel" id="tab-basicas" data-panel="basicas">
                <dl class="kpis">
                    <div class="kpi"><dt>Total de procesos</dt><dd>{{ $resultado['basicas']['total_procesos'] }}</dd></div>
                    <div class="kpi"><dt>Abiertos</dt><dd>{{ $resultado['basicas']['abiertos'] }}</dd></div>
                    <div class="kpi"><dt>Cerrados</dt><dd>{{ $resultado['basicas']['cerrados'] }}</dd></div>
                    <div class="kpi"><dt>Adjudicados</dt><dd>{{ $resultado['basicas']['adjudicados'] }}</dd></div>
                    <div class="kpi"><dt>Monto total asociado</dt><dd>{{ $peso($resultado['basicas']['monto_total']) }} <small><a href="{{ route('mercado.compras', ['q' => $filtros['producto'] ?? ($filtros['comprador'] ?? ''), 'region' => $filtros['region'] ?? null]) }}">ver compras</a></small></dd></div>
                </dl>
                <dl class="kpis">
                    <div class="kpi"><dt>Precio mínimo</dt><dd>{{ $peso($resultado['basicas']['precio_min']) }}</dd></div>
                    <div class="kpi"><dt>Precio máximo</dt><dd>{{ $peso($resultado['basicas']['precio_max']) }}</dd></div>
                    <div class="kpi"><dt>Precio promedio</dt><dd>{{ $peso($resultado['basicas']['precio_promedio']) }}</dd></div>
                    <div class="kpi"><dt>Mediana del precio</dt><dd>{{ $peso($resultado['basicas']['precio_mediana']) }}</dd></div>
                </dl>
                @php($activas = $resultado['licitaciones']->where('codigo_estado', 5))
                <h2 class="mp-sub">Licitaciones abiertas entre los resultados ({{ $activas->count() }})</h2>
                @if ($activas->isEmpty())
                    <p class="note">No hay licitaciones abiertas entre los resultados de esta búsqueda.</p>
                @else
                    <ul class="mp-list">
                        @foreach ($activas->take(20) as $lic)
                            @include('mercado._licitacion')
                        @endforeach
                    </ul>
                @endif
            </div>

            {{-- TERRITORIALES --}}
            <div class="mp-panel stat-grid" id="tab-territoriales" data-panel="territoriales">
                @include('mercado._ranking', ['titulo' => 'Regiones por cantidad de procesos', 'filas' => $resultado['territoriales']['regiones_por_conteo']])
                @include('mercado._ranking', ['titulo' => 'Regiones por monto adjudicado', 'filas' => $resultado['territoriales']['regiones_por_monto'], 'dinero' => true])
                @include('mercado._ranking', ['titulo' => 'Comunas que más compran', 'filas' => $resultado['territoriales']['comunas_por_conteo']])
                @include('mercado._ranking', ['titulo' => 'Regiones con mayor recurrencia (meses distintos con compras)', 'filas' => $resultado['territoriales']['regiones_recurrencia'], 'sufijo' => ' mes(es)'])
            </div>

            {{-- COMPRADORES --}}
            <div class="mp-panel stat-grid" id="tab-compradores" data-panel="compradores">
                @include('mercado._ranking', ['titulo' => 'Instituciones con mayor frecuencia', 'filas' => $resultado['compradores']['instituciones_por_frecuencia']])
                @include('mercado._ranking', ['titulo' => 'Instituciones con mayor monto', 'filas' => $resultado['compradores']['instituciones_por_monto'], 'dinero' => true])
                @include('mercado._ranking', ['titulo' => 'Por tipo de institución', 'filas' => $resultado['compradores']['por_tipo']])
            </div>

            {{-- COMPETITIVAS --}}
            <div class="mp-panel stat-grid" id="tab-competitivas" data-panel="competitivas">
                @include('mercado._ranking', ['titulo' => 'Proveedores con más adjudicaciones', 'filas' => $resultado['competitivas']['proveedores_por_adjudicaciones']])
                @include('mercado._ranking', ['titulo' => 'Proveedores con mayor monto adjudicado', 'filas' => $resultado['competitivas']['proveedores_por_monto'], 'dinero' => true])
                @if ($resultado['competitivas']['proveedores_dominantes']->isNotEmpty())
                    <section class="card mp-warn">
                        <h3><svg class="i"><use href="#i-alert"/></svg>Proveedores dominantes</h3>
                        <p class="muted small">Concentran el 20 % o más del monto adjudicado de esta búsqueda.</p>
                        <table class="mp-rank"><tbody>
                            @foreach ($resultado['competitivas']['proveedores_dominantes'] as $prov => $monto)
                                <tr><td>{{ $prov }}</td><td class="num">{{ $peso($monto) }}</td></tr>
                            @endforeach
                        </tbody></table>
                    </section>
                @endif
            </div>

            <div class="card mp-export">
                <div>
                    <h2>Exportar el análisis completo</h2>
                    <p class="muted small">Incluye Básicas, Territoriales, Compradores y Competitivas.</p>
                </div>
                <span class="row">
                    <a class="btn secondary" href="{{ route('mercado.exportar-avanzada', array_filter($filtros, fn ($v) => $v !== null && $v !== '')) }}"><svg class="i"><use href="#i-download"/></svg>Excel</a>
                    <a class="btn secondary" href="{{ route('mercado.exportar-avanzada-pdf', array_filter($filtros, fn ($v) => $v !== null && $v !== '')) }}"><svg class="i"><use href="#i-download"/></svg>PDF</a>
                </span>
            </div>
        @endif
        </div>
    @endif
</section>
@endsection
