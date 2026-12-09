<nav class="tabs" aria-label="Secciones de auditoría">
    <a href="{{ route('admin.auditoria.bitacora') }}" @class(['active' => request()->routeIs('admin.auditoria.bitacora')])><svg class="i"><use href="#i-audit"/></svg>Bitácora</a>
    <a href="{{ route('admin.auditoria.estadisticas') }}" @class(['active' => request()->routeIs('admin.auditoria.estadisticas')])><svg class="i"><use href="#i-chart"/></svg>Estadísticas</a>
    <a href="{{ route('admin.auditoria.seguridad') }}" @class(['active' => request()->routeIs('admin.auditoria.seguridad', 'admin.auditoria.incidente.*')])><svg class="i"><use href="#i-shield"/></svg>Seguridad</a>
</nav>
@if (session('ok'))
    <p class="flash ok" role="status">{{ session('ok') }}</p>
@endif
