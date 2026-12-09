// Menú lateral y accesibilidad (resources/js/shell.js) con un DOM simulado.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { JSDOM } from 'jsdom';

const HTML = `<!DOCTYPE html><html><body>
<aside class="sidebar" data-sidebar><button data-menu-close>x</button><a href="/boveda">Mi bóveda</a></aside>
<div data-scrim hidden></div>
<button data-menu aria-expanded="true"><span data-menu-label></span></button>
<div data-a11y-wrap><button data-a11y-toggle aria-expanded="false">Aa</button>
<div data-a11y><button data-theme-set="system"></button><button data-theme-set="dark"></button>
<button data-font-step="-1"></button><output data-font-label></output><button data-font-step="1"></button></div></div>
</body></html>`;

let run = 0;
async function load(isMobile) {
    const dom = new JSDOM(HTML, { url: 'https://boveda.test/' });
    const w = dom.window;
    w.matchMedia = () => ({ matches: isMobile, addEventListener() {} });
    Object.assign(globalThis, { window: w, document: w.document, localStorage: w.localStorage, sessionStorage: w.sessionStorage });
    await import(new URL(`../../resources/js/shell.js?run=${++run}`, import.meta.url).href);
    return { w, d: w.document, html: w.document.documentElement };
}

test('móvil: el botón abre el cajón y la X, el fondo o Esc lo cierran', async () => {
    const { w, d } = await load(true);
    const side = d.querySelector('[data-sidebar]');
    const menu = d.querySelector('[data-menu]');
    menu.click();
    assert.ok(side.classList.contains('open'));
    assert.equal(menu.getAttribute('aria-expanded'), 'true');
    d.querySelector('[data-menu-close]').click();
    assert.ok(!side.classList.contains('open'), 'la X cierra');
    menu.click();
    d.querySelector('[data-scrim]').click();
    assert.ok(!side.classList.contains('open'), 'el fondo cierra');
    menu.click();
    d.dispatchEvent(new w.KeyboardEvent('keydown', { key: 'Escape' }));
    assert.ok(!side.classList.contains('open'), 'Esc cierra');
    menu.click();
    side.querySelector('a').click();
    assert.ok(!side.classList.contains('open'), 'elegir una opción cierra');
});

test('escritorio: el botón colapsa y expande la barra y lo recuerda', async () => {
    const { d, html, w } = await load(false);
    const menu = d.querySelector('[data-menu]');
    menu.click();
    assert.equal(html.getAttribute('data-sidebar'), 'collapsed');
    assert.equal(w.localStorage.getItem('bv.menu'), 'colapsado');
    assert.equal(menu.getAttribute('aria-expanded'), 'false');
    menu.click();
    assert.equal(html.getAttribute('data-sidebar'), null);
    assert.equal(w.localStorage.getItem('bv.menu'), null);
});

test('accesibilidad: tema y letra se aplican y se recuerdan', async () => {
    const { d, html, w } = await load(true);
    d.querySelector('[data-a11y-toggle]').click();
    assert.ok(d.querySelector('[data-a11y-wrap]').classList.contains('open'));
    d.querySelector('[data-theme-set="dark"]').click();
    assert.equal(html.getAttribute('data-theme'), 'dark');
    assert.equal(w.localStorage.getItem('bv.tema'), 'dark');
    d.querySelector('[data-font-step="1"]').click();
    d.querySelector('[data-font-step="1"]').click();
    assert.equal(html.getAttribute('data-font'), '2');
    assert.equal(d.querySelector('[data-font-label]').textContent, '125%');
    d.querySelector('[data-theme-set="system"]').click();
    assert.equal(html.getAttribute('data-theme'), null);
});
