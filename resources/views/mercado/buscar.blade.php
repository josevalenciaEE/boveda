@extends('layouts.app', ['page' => 'resources/js/pages/mercado.js'])
@section('title', 'Mercado Público')

@section('content')
<section class="mp">
    @include('mercado._tabs')
    @include('mercado._pregunta')

    <form class="card mp-search" method="GET" action="{{ route('mercado.buscar') }}" role="search">
        <label class="field mp-q">
            <span>Producto o servicio</span>
            <input type="search" name="q" value="{{ $q }}" placeholder="Ej.: notebook, mobiliario, servicio de aseo…">
        </label>
        <label class="field">
            <span>Región</span>
            <select name="region">
                <option value="">Todas las regiones</option>
                @foreach ($regionesChile as $r)
                    <option value="{{ $r }}" @selected($region === $r)>{{ $r }}</option>
                @endforeach
            </select>
        </label>
        <label class="field">
            <span>Categoría</span>
            <select name="categoria">
                <option value="">Todas las categorías</option>
                @foreach ($categorias as $c)
                    <option value="{{ $c }}" @selected(($categoria ?? '') === $c)>{{ \Illuminate\Support\Str::limit($c, 45) }}</option>
                @endforeach
            </select>
        </label>
        <button class="btn" type="submit"><svg class="i"><use href="#i-search"/></svg>Buscar</button>
    </form>

    @if ($alertas->isNotEmpty())
        <div class="card mp-chips">
            <div class="section-row">
                <h2>Mis alertas</h2>
                <a class="btn small secondary" href="{{ route('mercado.alertas') }}">Ver todas</a>
            </div>
            <p class="row">
                @foreach ($alertas->take(6) as $a)
                    <a href="{{ route('mercado.buscar', ['q' => $a->palabras_clave, 'region' => $a->region_filtro]) }}" @class(['badge', 'brand' => $a->activo])>{{ $a->nombre }}{{ $a->activo ? '' : ' (pausada)' }}</a>
                @endforeach
            </p>
        </div>
    @endif

    @if ($q === '')
        @if ($ventas)
            <div class="card">
                <h2>Ventas de {{ config('empresa.nombre') }} al Estado</h2>
                <p class="muted small">Ítems adjudicados al RUT {{ config('empresa.rut') }} en las licitaciones que ya están en la base.</p>
                <dl class="kpis">
                    <div class="kpi"><dt>Total vendido (precio unitario)</dt><dd>${{ number_format($ventas['total_vendido'], 0, ',', '.') }}</dd></div>
                    <div class="kpi"><dt>Ítems adjudicados</dt><dd>{{ $ventas['cantidad_contratos'] }}</dd></div>
                </dl>
                @if ($ventas['organismos']->isNotEmpty())
                    <p class="small"><strong>Compradores:</strong> {{ $ventas['organismos']->implode(' · ') }}</p>
                @endif
                @if ($oportunidades->isNotEmpty())
                    <h3 class="mp-sub">Licitaciones abiertas en tu mismo rubro</h3>
                    <ul class="mp-list">
                        @foreach ($oportunidades as $lic)
                            @include('mercado._licitacion')
                        @endforeach
                    </ul>
                @endif
            </div>
        @else
            <div class="card empty">
                <svg class="i"><use href="#i-tender"/></svg>
                <h2>Busca en las compras del Estado</h2>
                <p class="muted">Encuentra licitaciones abiertas, el precio de mercado de un producto y qué regiones compran más. Para un análisis completo usa <a href="{{ route('mercado.avanzada') }}">Análisis de mercado</a>.</p>
            </div>
        @endif
    @else
        @if ($estadisticas && $estadisticas['count'] > 0)
            <dl class="kpis">
                <div class="kpi"><dt>Precio más bajo</dt><dd>${{ number_format($estadisticas['min'], 0, ',', '.') }}</dd></div>
                <div class="kpi"><dt>Precio promedio</dt><dd>${{ number_format($estadisticas['promedio'], 0, ',', '.') }}</dd></div>
                <div class="kpi"><dt>Precio más alto</dt><dd>${{ number_format($estadisticas['max'], 0, ',', '.') }}</dd></div>
                <div class="kpi"><dt>Compras registradas</dt><dd>{{ $estadisticas['count'] }} <small><a href="{{ route('mercado.compras', ['q' => $q, 'region' => $region]) }}">ver compras</a></small></dd></div>
            </dl>
        @endif

        @if ($regiones->isNotEmpty())
            <div class="card">
                <h2>Regiones que más compran «{{ $q }}»</h2>
                <p class="row">
                    @foreach ($regiones as $r)
                        <span class="badge">{{ $r->region }} · {{ $r->total }}</span>
                    @endforeach
                </p>
            </div>
        @endif

        <form class="card mp-save" method="POST" action="{{ route('mercado.guardar-busqueda') }}">
            @csrf
            <div>
                <h2>Guardar esta búsqueda como alerta</h2>
                <p class="muted small">Te avisamos por correo cuando aparezcan licitaciones nuevas que calcen.</p>
            </div>
            <input type="hidden" name="palabras_clave" value="{{ $q }}">
            <input type="hidden" name="region_filtro" value="{{ $region }}">
            <div class="mp-save-row">
                <label class="field"><span>Nombre de la alerta</span><input type="text" name="nombre" maxlength="255" required placeholder="Ej.: Notebooks RM"></label>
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

        <div class="section-row mp-results-head">
            <h2>Licitaciones abiertas encontradas</h2>
            <span class="row">
                <a class="btn small secondary" href="{{ route('mercado.exportar', ['q' => $q, 'region' => $region]) }}"><svg class="i"><use href="#i-download"/></svg>Excel</a>
                <a class="btn small secondary" href="{{ route('mercado.exportar-pdf', ['q' => $q, 'region' => $region]) }}"><svg class="i"><use href="#i-download"/></svg>PDF</a>
            </span>
        </div>
        @if ($resultados->isEmpty())
            <div class="card empty">
                <svg class="i"><use href="#i-search"/></svg>
                <h2>Aún no hay licitaciones abiertas con ese término</h2>
                <p class="muted">La base se completa día a día. Guarda una alerta para enterarte apenas aparezca algo.</p>
            </div>
        @else
            <ul class="mp-list">
                @foreach ($resultados as $lic)
                    @include('mercado._licitacion')
                @endforeach
            </ul>
            @include('mercado._pager', ['p' => $resultados])
        @endif
    @endif
</section>
@endsection
