{{-- Navegación del módulo Mercado Público --}}
@php($nAlertas = \App\Models\MercadoPublico\Alerta::where('user_id', auth()->id())->where('activo', true)->count())
<nav class="tabs" aria-label="Mercado Público">
    <a href="{{ route('mercado.buscar') }}" @class(['active' => request()->routeIs('mercado.buscar', 'mercado.compras')])><svg class="i"><use href="#i-search"/></svg>Buscar</a>
    <a href="{{ route('mercado.avanzada') }}" @class(['active' => request()->routeIs('mercado.avanzada')])><svg class="i"><use href="#i-chart"/></svg>Análisis de mercado</a>
    <a href="{{ route('mercado.alertas') }}" @class(['active' => request()->routeIs('mercado.alertas', 'mercado.alerta.*')])><svg class="i"><use href="#i-mail"/></svg>Mis alertas @if ($nAlertas)<span class="badge brand">{{ $nAlertas }}</span>@endif</a>
    @if (auth()->user()->is_admin)
        <a href="{{ route('admin.mercado') }}" @class(['active' => request()->routeIs('admin.mercado*')])><svg class="i"><use href="#i-audit"/></svg>Sincronización</a>
    @endif
</nav>

@if (session('ok'))
    <p class="flash ok" role="status">{{ session('ok') }}</p>
@endif
@if (session('error'))
    <p class="flash error" role="alert">{{ session('error') }}</p>
@endif
@if ($errors->any())
    <ul class="flash error problems" role="alert">
        @foreach ($errors->all() as $e)<li>{{ $e }}</li>@endforeach
    </ul>
@endif
