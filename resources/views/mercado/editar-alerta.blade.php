@extends('layouts.app', ['page' => 'resources/js/pages/mercado.js'])
@section('title', 'Editar alerta')

@section('content')
<section class="mp">
    @include('mercado._tabs')

    <form class="card mp-narrow" method="POST" action="{{ route('mercado.alerta.actualizar', $alerta) }}">
        @csrf @method('PUT')
        <a class="back-link" href="{{ route('mercado.alertas') }}"><svg class="i"><use href="#i-back"/></svg>Mis alertas</a>
        <label class="field"><span>Nombre de la alerta</span><input type="text" name="nombre" maxlength="255" required value="{{ old('nombre', $alerta->nombre) }}"></label>
        <label class="field"><span>Palabras clave</span><input type="text" name="palabras_clave" maxlength="255" required value="{{ old('palabras_clave', $alerta->palabras_clave) }}"></label>
        <div class="grid-2">
            <label class="field"><span>Región (opcional)</span>
                <select name="region_filtro">
                    <option value="">Todas las regiones</option>
                    @foreach ($regionesChile as $r)<option value="{{ $r }}" @selected(old('region_filtro', $alerta->region_filtro) === $r)>{{ $r }}</option>@endforeach
                </select>
            </label>
            <label class="field"><span>Frecuencia de revisión</span>
                <select name="frecuencia" required>
                    @foreach (\App\Models\MercadoPublico\Alerta::FRECUENCIAS as $k => $nombre)<option value="{{ $k }}" @selected(old('frecuencia', $alerta->frecuencia) === $k)>{{ $nombre }}</option>@endforeach
                </select>
            </label>
        </div>
        <div class="row"><button class="btn" type="submit"><svg class="i"><use href="#i-check"/></svg>Guardar cambios</button></div>
    </form>
</section>
@endsection
