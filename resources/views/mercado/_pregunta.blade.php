{{-- Búsqueda en lenguaje natural (actuales o históricas). Sin JS en línea: mercado.js muestra los campos de rango. --}}
<form class="card mp-ask" method="POST" action="{{ route('mercado.buscar-natural') }}" data-pregunta>
    @csrf
    <label class="field">
        <span>Pregunta en lenguaje natural</span>
        <input type="text" name="texto" maxlength="255" required placeholder="Ej.: ¿Dónde se vende más arroz? · ¿Quién compra notebooks? · ¿Quién se adjudica pintura?">
    </label>
    <div class="mp-ask-row">
        <label class="field">
            <span>Licitaciones</span>
            <select name="modo" data-modo>
                <option value="actuales">Actuales</option>
                <option value="historicas">Históricas</option>
            </select>
        </label>
        <label class="field" data-rango hidden>
            <span>Período</span>
            <select name="rango_preset" data-preset>
                <option value="3">Últimos 3 meses</option>
                <option value="6">Últimos 6 meses</option>
                <option value="12" selected>Último año</option>
                <option value="24">Últimos 24 meses</option>
                <option value="custom">Rango personalizado…</option>
            </select>
        </label>
        <label class="field" data-custom hidden><span>Desde</span><input type="date" name="fecha_desde_natural"></label>
        <label class="field" data-custom hidden><span>Hasta</span><input type="date" name="fecha_hasta_natural"></label>
        <button class="btn" type="submit"><svg class="i"><use href="#i-search"/></svg>Preguntar</button>
    </div>
    <p class="muted small">Identificamos el producto y te llevamos a la parte del análisis que responde tu pregunta. Las históricas que aún no están en la base se completan en segundo plano y te avisamos por correo.</p>
</form>
