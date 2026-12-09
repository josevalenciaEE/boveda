@extends('layouts.app', ['page' => 'resources/js/pages/mercado.js'])
@section('title', 'Compras registradas')

@section('content')
<section class="mp">
    @include('mercado._tabs')

    <div class="section-row">
        <div>
            <a class="back-link" href="{{ route('mercado.buscar', ['q' => $q, 'region' => $region]) }}"><svg class="i"><use href="#i-back"/></svg>Volver a la búsqueda</a>
            <h2>Compras registradas: «{{ $q }}»</h2>
            <p class="muted small">Ítems ya adjudicados que calzan con tu búsqueda{{ $region ? ' en '.$region : '' }}, del precio más alto al más bajo.</p>
        </div>
    </div>

    <div class="card">
        <div class="table-wrap">
            <table class="users">
                <thead>
                    <tr><th scope="col">Producto</th><th scope="col">Organismo comprador</th><th scope="col">Región</th><th scope="col">Proveedor adjudicado</th><th scope="col">Precio unitario</th><th scope="col"><span class="sr">Acciones</span></th></tr>
                </thead>
                <tbody>
                @forelse ($items as $item)
                    <tr>
                        <td data-label="Producto"><strong>{{ $item->nombre_producto }}</strong><br><span class="muted small">{{ \Illuminate\Support\Str::limit($item->licitacion->nombre ?? '', 60) }}</span></td>
                        <td data-label="Organismo">{{ $item->licitacion->organismo_nombre ?? '—' }}</td>
                        <td data-label="Región">{{ $item->licitacion->region ?? '—' }}</td>
                        <td data-label="Proveedor">{{ $item->proveedor_nombre ?: '—' }}</td>
                        <td data-label="Precio unitario" class="num"><strong>${{ number_format($item->monto_unitario, 0, ',', '.') }}</strong></td>
                        <td class="actions"><a class="btn small secondary" href="{{ route('mercado.ver', $item->licitacion_id) }}">Ver detalle</a></td>
                    </tr>
                @empty
                    <tr><td colspan="6" class="muted">No hay compras registradas todavía para esta búsqueda.</td></tr>
                @endforelse
                </tbody>
            </table>
        </div>
        @if ($items instanceof \Illuminate\Contracts\Pagination\LengthAwarePaginator)
            @include('mercado._pager', ['p' => $items])
        @endif
    </div>
</section>
@endsection
