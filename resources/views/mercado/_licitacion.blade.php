{{-- Una licitación en una lista de resultados --}}
<li class="mp-lic">
    <div class="mp-lic-body">
        <a class="mp-lic-name" href="{{ route('mercado.ver', $lic->id) }}">{{ $lic->nombre ?: $lic->codigo_externo }}</a>
        <p class="muted small">{{ $lic->organismo_nombre ?: 'Organismo sin nombre' }} · {{ $lic->region ?: 'Sin región' }} · Cierra: {{ $lic->fechaLocal('fecha_cierre', 'd/m/Y H:i') }}</p>
    </div>
    <div class="row">
        <a class="btn small secondary" href="{{ route('mercado.ver', $lic->id) }}">Ver detalle</a>
        <a class="btn small secondary" href="{{ $lic->urlFicha() }}" target="_blank" rel="noopener noreferrer"><svg class="i"><use href="#i-link"/></svg>Mercado Público</a>
    </div>
</li>
