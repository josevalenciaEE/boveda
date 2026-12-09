@extends('layouts.app', ['page' => 'resources/js/pages/mercado.js'])
@section('title', 'Mis alertas de licitaciones')

@section('content')
<section class="mp">
    @include('mercado._tabs')

    @if ($alertas->isEmpty())
        <div class="card empty">
            <svg class="i"><use href="#i-mail"/></svg>
            <h2>Aún no tienes alertas</h2>
            <p class="muted">Busca un producto o arma un análisis y guárdalo como alerta: te avisaremos por correo cuando aparezcan licitaciones nuevas.</p>
            <a class="btn" href="{{ route('mercado.buscar') }}"><svg class="i"><use href="#i-search"/></svg>Buscar licitaciones</a>
        </div>
    @else
        <div class="card">
            <p class="muted small">Recibes un correo con hasta 3 licitaciones nuevas por alerta y un recordatorio el día antes de que cierren.</p>
            <ul class="mp-list">
                @foreach ($alertas as $a)
                    <li class="mp-lic">
                        <div class="mp-lic-body">
                            <strong>{{ $a->nombre }}</strong>
                            @unless ($a->activo)<span class="badge">Pausada</span>@endunless
                            @if ($a->filtros_avanzados)<span class="badge brand">Análisis</span>@endif
                            <p class="muted small">«{{ $a->palabras_clave }}»{{ $a->region_filtro ? ' · '.$a->region_filtro : '' }} · Revisión {{ $a->frecuencia }}{{ $a->ultima_ejecucion ? ' · última: '.$a->ultima_ejecucion->timezone(config('mercado_publico.zona_horaria'))->format('d/m/Y') : '' }}</p>
                        </div>
                        <div class="row">
                            @if ($a->filtros_avanzados)
                                <a class="btn small secondary" href="{{ route('mercado.avanzada', $a->filtros_avanzados) }}">Ver análisis</a>
                            @else
                                <a class="btn small secondary" href="{{ route('mercado.alerta.editar', $a) }}"><svg class="i"><use href="#i-edit"/></svg>Editar</a>
                            @endif
                            <form method="POST" action="{{ route('mercado.alerta.toggle', $a) }}">
                                @csrf
                                <button class="btn small secondary" type="submit">{{ $a->activo ? 'Pausar' : 'Activar' }}</button>
                            </form>
                            <form method="POST" action="{{ route('mercado.alerta.eliminar', $a) }}" data-confirm="¿Eliminar la alerta «{{ $a->nombre }}»?">
                                @csrf @method('DELETE')
                                <button class="btn small danger" type="submit"><svg class="i"><use href="#i-trash"/></svg>Eliminar</button>
                            </form>
                        </div>
                    </li>
                @endforeach
            </ul>
        </div>
    @endif
</section>
@endsection
