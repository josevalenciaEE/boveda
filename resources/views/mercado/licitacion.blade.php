@extends('layouts.app', ['page' => 'resources/js/pages/mercado.js'])
@section('title', 'Licitación '.$licitacion->codigo_externo)

@section('content')
<section class="mp">
    @include('mercado._tabs')

    <div class="card">
        <a class="back-link" href="{{ url()->previous() !== url()->current() ? url()->previous() : route('mercado.buscar') }}"><svg class="i"><use href="#i-back"/></svg>Volver</a>
        <h2>{{ $licitacion->nombre ?: $licitacion->codigo_externo }}</h2>
        <p class="muted small">{{ $licitacion->codigo_externo }} @if ($licitacion->tipo_comprador)· <span class="badge">{{ $licitacion->tipo_comprador }}</span>@endif</p>
        <dl class="kv mp-kv">
            <dt>Organismo</dt><dd>{{ $licitacion->organismo_nombre ?: '—' }}</dd>
            <dt>Región</dt><dd>{{ $licitacion->region ?: '—' }}</dd>
            <dt>Comuna</dt><dd>{{ $licitacion->comuna ?: '—' }}</dd>
            <dt>Estado</dt><dd>{{ $licitacion->estado ?: (\App\Models\MercadoPublico\Licitacion::ESTADOS[$licitacion->codigo_estado] ?? '—') }}</dd>
            <dt>Monto estimado</dt><dd>{{ $licitacion->monto_estimado ? '$'.number_format($licitacion->monto_estimado, 0, ',', '.').($licitacion->moneda && $licitacion->moneda !== 'CLP' ? ' '.$licitacion->moneda : '') : '—' }}</dd>
            <dt>Publicación</dt><dd>{{ $licitacion->fechaLocal('fecha_publicacion') }}</dd>
            <dt>Cierre</dt><dd>{{ $licitacion->fechaLocal('fecha_cierre', 'd/m/Y H:i') }}</dd>
            <dt>Adjudicación</dt><dd>{{ $licitacion->fechaLocal('fecha_adjudicacion') }}</dd>
        </dl>
        <p class="mp-desc">{{ $licitacion->descripcion ?: 'Sin descripción disponible.' }}</p>
        <div class="row">
            <a class="btn" href="{{ $licitacion->urlFicha() }}" target="_blank" rel="noopener noreferrer"><svg class="i"><use href="#i-link"/></svg>Ir a la licitación en Mercado Público</a>
        </div>
    </div>

    <div class="card">
        <h2>Ítems</h2>
        <div class="table-wrap">
            <table class="users">
                <thead><tr><th scope="col">Producto</th><th scope="col">Categoría</th><th scope="col">Cantidad</th><th scope="col">Proveedor adjudicado</th><th scope="col">Precio unitario</th></tr></thead>
                <tbody>
                @forelse ($licitacion->items as $item)
                    <tr>
                        <td data-label="Producto"><strong>{{ $item->nombre_producto }}</strong>@if ($item->descripcion)<br><span class="muted small">{{ \Illuminate\Support\Str::limit($item->descripcion, 120) }}</span>@endif</td>
                        <td data-label="Categoría" class="small">{{ $item->categoria }}</td>
                        <td data-label="Cantidad" class="num">{{ $item->cantidad ? rtrim(rtrim(number_format($item->cantidad, 2, ',', '.'), '0'), ',').' '.$item->unidad_medida : '—' }}</td>
                        <td data-label="Proveedor">{{ $item->proveedor_nombre ?: '—' }}</td>
                        <td data-label="Precio unitario" class="num">{{ $item->monto_unitario ? '$'.number_format($item->monto_unitario, 0, ',', '.') : '—' }}</td>
                    </tr>
                @empty
                    <tr><td colspan="5" class="muted">Sin ítems registrados para esta licitación.</td></tr>
                @endforelse
                </tbody>
            </table>
        </div>
    </div>
</section>
@endsection
