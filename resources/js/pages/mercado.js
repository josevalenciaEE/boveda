// Mercado Público: comportamiento de las páginas del módulo (sin JavaScript en línea, por la CSP).
// Todo es mejora progresiva: sin este archivo los formularios funcionan y las secciones del análisis se ven completas.

// Confirmación antes de acciones sensibles
document.querySelectorAll('form[data-confirm]').forEach((form) => {
    form.addEventListener('submit', (e) => {
        if (!window.confirm(form.dataset.confirm)) e.preventDefault();
    });
});

// Pregunta en lenguaje natural: el período solo aplica a "Históricas"; las fechas, solo al rango personalizado
document.querySelectorAll('[data-pregunta]').forEach((form) => {
    const modo = form.querySelector('[data-modo]');
    const preset = form.querySelector('[data-preset]');
    const rango = form.querySelector('[data-rango]');
    const custom = form.querySelectorAll('[data-custom]');
    if (!modo || !preset || !rango) return;

    const actualizar = () => {
        const historico = modo.value === 'historicas';
        rango.hidden = !historico;
        const personalizado = historico && preset.value === 'custom';
        custom.forEach((el) => {
            el.hidden = !personalizado;
            const input = el.querySelector('input');
            if (input) input.required = personalizado;
        });
    };
    modo.addEventListener('change', actualizar);
    preset.addEventListener('change', actualizar);
    actualizar();
});

// Análisis de mercado: pestañas Básicas / Territoriales / Compradores / Competitivas
const resultados = document.querySelector('[data-resultados]');
if (resultados) {
    const tabs = [...resultados.querySelectorAll('[data-tab]')];
    const panels = [...resultados.querySelectorAll('[data-panel]')];

    const mostrar = (clave, enfocar = false) => {
        if (!panels.some((p) => p.dataset.panel === clave)) clave = 'basicas';
        tabs.forEach((t) => {
            const activa = t.dataset.tab === clave;
            t.classList.toggle('active', activa);
            if (activa) t.setAttribute('aria-current', 'true');
            else t.removeAttribute('aria-current');
        });
        panels.forEach((p) => { p.hidden = p.dataset.panel !== clave; });
        if (enfocar) tabs.find((t) => t.dataset.tab === clave)?.focus();
    };

    tabs.forEach((t) => {
        t.addEventListener('click', (e) => {
            e.preventDefault();
            mostrar(t.dataset.tab);
            history.replaceState(null, '', `#tab-${t.dataset.tab}`);
        });
        t.addEventListener('keydown', (e) => {
            if (e.key !== 'ArrowRight' && e.key !== 'ArrowLeft') return;
            e.preventDefault();
            const i = tabs.indexOf(t) + (e.key === 'ArrowRight' ? 1 : -1);
            mostrar(tabs[(i + tabs.length) % tabs.length].dataset.tab, true);
        });
    });

    const desdeUrl = location.hash.startsWith('#tab-') ? location.hash.slice(5) : null;
    mostrar(desdeUrl || resultados.dataset.tabInicial || 'basicas');
    if (tabs.length) resultados.scrollIntoView({ block: 'start' });
}
