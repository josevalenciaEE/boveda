@if (! empty($compact))
<div class="a11y-wrap" data-a11y-wrap>
    <button type="button" class="icon-btn a11y-toggle" data-a11y-toggle aria-expanded="false" aria-controls="a11y-panel" title="Accesibilidad: tema y tamaño de letra">
        <span aria-hidden="true" class="aa">Aa</span><span class="sr">Accesibilidad: tema y tamaño de letra</span>
    </button>
@endif
<div class="a11y" data-a11y id="a11y-panel">
    <div class="seg" role="group" aria-label="Tema de color">
        <button type="button" data-theme-set="system" aria-pressed="true" title="Tema del sistema"><svg class="i"><use href="#i-monitor"/></svg><span class="sr">Tema del sistema</span></button>
        <button type="button" data-theme-set="light" aria-pressed="false" title="Tema claro"><svg class="i"><use href="#i-sun"/></svg><span class="sr">Tema claro</span></button>
        <button type="button" data-theme-set="dark" aria-pressed="false" title="Tema oscuro"><svg class="i"><use href="#i-moon"/></svg><span class="sr">Tema oscuro</span></button>
    </div>
    <div class="seg" role="group" aria-label="Tamaño de letra">
        <button type="button" data-font-step="-1" title="Letra más pequeña"><span aria-hidden="true" class="a-small">A</span><span class="sr">Letra más pequeña</span></button>
        <output data-font-label aria-live="polite">100%</output>
        <button type="button" data-font-step="1" title="Letra más grande"><span aria-hidden="true" class="a-big">A</span><span class="sr">Letra más grande</span></button>
    </div>
</div>
@if (! empty($compact))
</div>
@endif
