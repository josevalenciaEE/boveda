@if ($p->hasPages())
    <div class="pager">
        <span class="muted small">Página {{ $p->currentPage() }} de {{ $p->lastPage() }} · {{ $p->total() }} resultado(s)</span>
        <span class="row">
            @if ($p->previousPageUrl())<a class="btn small secondary" href="{{ $p->previousPageUrl() }}">Anterior</a>@endif
            @if ($p->nextPageUrl())<a class="btn small secondary" href="{{ $p->nextPageUrl() }}">Siguiente</a>@endif
        </span>
    </div>
@endif
