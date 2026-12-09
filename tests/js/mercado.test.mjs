// Mercado Público: pestañas del análisis y campos de la pregunta en lenguaje natural (mercado.js) con jsdom.
// Ejecutar: node --test tests/js/
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { JSDOM } from 'jsdom';

const ROOT = new URL('../../', import.meta.url);

// Toma el HTML real de las vistas (sin Blade) para que la prueba siga a los atributos data-*
function vista(nombre) {
    return readFileSync(new URL(`resources/views/mercado/${nombre}.blade.php`, ROOT), 'utf8')
        .replace(/\{\{--[\s\S]*?--\}\}/g, '')
        .replace(/@csrf|@method\([^)]*\)/g, '')
        .replace(/\{\{[\s\S]*?\}\}/g, 'X');
}

async function cargar(html, url) {
    const dom = new JSDOM(`<!DOCTYPE html><body>${html}</body>`, { url });
    const g = globalThis;
    Object.assign(g, { window: dom.window, document: dom.window.document, location: dom.window.location, history: dom.window.history });
    dom.window.HTMLElement.prototype.scrollIntoView = () => {};
    g.window.confirm = () => false;
    await import(`../../resources/js/pages/mercado.js?${Math.random()}`);
    return dom.window.document;
}

const resultados = (inicial) => `
<div data-resultados data-tab-inicial="${inicial}">
  <nav class="tabs">
    <a href="#tab-basicas" data-tab="basicas" class="active">Básicas</a>
    <a href="#tab-territoriales" data-tab="territoriales">Territoriales</a>
    <a href="#tab-compradores" data-tab="compradores">Compradores</a>
    <a href="#tab-competitivas" data-tab="competitivas">Competitivas</a>
  </nav>
  <div data-panel="basicas">B</div><div data-panel="territoriales">T</div>
  <div data-panel="compradores">C</div><div data-panel="competitivas">P</div>
</div>`;

const visibles = (doc) => [...doc.querySelectorAll('[data-panel]')].filter((p) => !p.hidden).map((p) => p.dataset.panel);

test('el análisis abre en la pestaña que eligió el lenguaje natural y cambia con clic y flechas', async () => {
    const doc = await cargar(resultados('compradores'), 'https://boveda.test/mercado-publico/avanzada?producto=arroz&tab=compradores');
    assert.deepEqual(visibles(doc), ['compradores']);
    assert.equal(doc.querySelector('[data-tab="compradores"]').getAttribute('aria-current'), 'true');

    doc.querySelector('[data-tab="competitivas"]').click();
    assert.deepEqual(visibles(doc), ['competitivas']);
    assert.equal(doc.defaultView.location.hash, '#tab-competitivas');

    const tab = doc.querySelector('[data-tab="competitivas"]');
    tab.dispatchEvent(new doc.defaultView.KeyboardEvent('keydown', { key: 'ArrowRight', bubbles: true }));
    assert.deepEqual(visibles(doc), ['basicas']);
});

test('una pestaña desconocida vuelve a Básicas', async () => {
    const doc = await cargar(resultados('inventada'), 'https://boveda.test/mercado-publico/avanzada');
    assert.deepEqual(visibles(doc), ['basicas']);
});

test('pregunta: el período solo aparece en Históricas y las fechas solo en rango personalizado', async () => {
    const doc = await cargar(vista('_pregunta'), 'https://boveda.test/mercado-publico');
    const modo = doc.querySelector('[data-modo]');
    const preset = doc.querySelector('[data-preset]');
    const rango = doc.querySelector('[data-rango]');
    const fechas = [...doc.querySelectorAll('[data-custom]')];
    const cambiar = (el, v) => { el.value = v; el.dispatchEvent(new doc.defaultView.Event('change')); };

    assert.equal(rango.hidden, true);
    cambiar(modo, 'historicas');
    assert.equal(rango.hidden, false);
    assert.ok(fechas.every((f) => f.hidden));
    cambiar(preset, 'custom');
    assert.ok(fechas.every((f) => !f.hidden && f.querySelector('input').required));
    cambiar(modo, 'actuales');
    assert.equal(rango.hidden, true);
    assert.ok(fechas.every((f) => f.hidden && !f.querySelector('input').required));
});

test('eliminar una alerta pide confirmación (sin JavaScript en línea)', async () => {
    const html = vista('alertas').match(/<form method="POST" action="X" data-confirm="[^"]*">[\s\S]*?<\/form>/)[0];
    assert.doesNotMatch(vista('alertas'), /onsubmit|onclick/);
    const doc = await cargar(html, 'https://boveda.test/mercado-publico/alertas');
    const form = doc.querySelector('form[data-confirm]');
    const ev = new doc.defaultView.Event('submit', { cancelable: true });
    form.dispatchEvent(ev);
    assert.equal(ev.defaultPrevented, true);
});

test('ninguna vista del módulo trae script o estilo en línea (CSP)', () => {
    for (const v of ['buscar', 'avanzada', 'compras', 'alertas', 'editar-alerta', 'licitacion', '_pregunta', '_tabs', '_licitacion', '_ranking', '_pager']) {
        const src = readFileSync(new URL(`resources/views/mercado/${v}.blade.php`, ROOT), 'utf8');
        assert.doesNotMatch(src, /<script|style="|\son[a-z]+="/i, v);
    }
    const admin = readFileSync(new URL('resources/views/admin/mercado/index.blade.php', ROOT), 'utf8');
    assert.doesNotMatch(admin, /<script|style="|\son[a-z]+="/i);
});
