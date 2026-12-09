{{-- Asistente de ayuda (1.9.0): panel lateral que abre el botón "Ayuda" de la barra superior. Lo maneja resources/js/ayuda-widget.js. --}}
<aside class="ayuda" id="ayuda-panel" data-ayuda hidden role="dialog" aria-modal="false" aria-labelledby="ayuda-title">
    <div class="ayuda-head">
        <h2 id="ayuda-title"><svg class="i"><use href="#i-help"/></svg>Ayuda</h2>
        <button type="button" class="icon-btn" data-ayuda-temas title="Ver todos los temas"><svg class="i"><use href="#i-grid"/></svg><span class="sr">Ver todos los temas</span></button>
        <button type="button" class="icon-btn" data-ayuda-close title="Cerrar ayuda"><svg class="i"><use href="#i-close"/></svg><span class="sr">Cerrar ayuda</span></button>
    </div>
    <div class="ayuda-log" data-ayuda-log role="log" aria-live="polite" aria-relevant="additions"></div>
    <form class="ayuda-form" data-ayuda-form novalidate>
        <label class="sr" for="ayuda-input">Escribe tu duda</label>
        <input id="ayuda-input" type="text" name="q" maxlength="300" autocomplete="off" placeholder="Escribe tu duda, por ejemplo: cómo comparto una clave">
        <button class="btn" type="submit" title="Preguntar"><svg class="i"><use href="#i-next"/></svg><span class="sr">Preguntar</span></button>
        <p class="muted small">No escribas contraseñas ni datos personales: lo que no tenga respuesta se guarda (sin tu nombre) para mejorar la ayuda.</p>
    </form>
</aside>
