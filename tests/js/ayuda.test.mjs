// Asistente de ayuda: búsqueda sobre el banco real (database/data/ayuda-banco.php), formato de respuestas y el panel
// en jsdom con un backend falso. La parte del banco requiere `php`; si no está, se omite.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import { JSDOM, VirtualConsole } from 'jsdom';
import * as H from '../../resources/js/data/ayuda.js';

const ROOT = new URL('../../', import.meta.url);
const bank = (() => {
    try {
        const file = fileURLToPath(new URL('database/data/ayuda-banco.php', ROOT));
        const code = '$b = require $argv[1]; foreach ($b as $i => &$e) { $e["id"] = $i + 1; $e["consultas"] = 0; } echo json_encode($b);';
        return JSON.parse(execFileSync('php', ['-r', code, '--', file]).toString());
    } catch {
        return null;
    }
})();

test('banco inicial: claves únicas, perfiles y módulos válidos, enlaces internos seguros', { skip: !bank && 'php no disponible' }, () => {
    const perfiles = ['todos', 'admin', 'supervisor', 'vendedor', 'custodio'];
    const modulos = [null, 'claves', 'calendario', 'listas', 'mercado_publico', 'ventas', 'usuarios', 'auditoria'];
    assert.ok(bank.length >= 90, `banco con ${bank.length} preguntas`);
    assert.equal(new Set(bank.map((e) => e.clave)).size, bank.length);
    for (const e of bank) {
        assert.ok(e.perfiles.length && e.perfiles.every((p) => perfiles.includes(p)), e.clave);
        assert.ok(modulos.includes(e.modulo), e.clave);
        assert.ok(!/—/.test(e.respuesta + e.titulo), `sin guion largo: ${e.clave}`);
        for (const b of H.parseAnswer(e.respuesta)) {
            for (const parts of b.t === 'p' ? [b.parts] : b.items) for (const p of parts) if (p.t === 'a') assert.ok(H.safeHref(p.href), e.clave);
        }
    }
    // cada categoría del banco existe en config/ayuda.php
    const cfg = readFileSync(new URL('config/ayuda.php', ROOT), 'utf8');
    for (const c of new Set(bank.map((e) => e.categoria))) assert.ok(cfg.includes(`'${c}'`), c);
});

test('búsqueda: encuentra la respuesta con palabras propias, sinónimos y errores de tipeo', { skip: !bank && 'php no disponible' }, () => {
    const idx = H.buildIndex(bank);
    const clave = (q) => bank.find((b) => b.id === H.search(idx, q).mejor?.id)?.clave ?? null;
    const cases = {
        'como cargo una ficha tecnica': 'cat-fichas', 'como crear una base de datos': 'listas-crear', 'como creo una clave': 'claves-crear',
        'olvidé mi contraseña': 'acceso-olvide', 'crear usuario nuevo': 'adm-invitar', 'importar excel a una base': 'listas-importar',
        'como envio la cotizacion al cliente': 'cot-pdf-enviar', 'cotisacion nueva': 'cot-crear', 'perdi el celular': 'acceso-sin-telefono',
        'como comparto una clave con un compañero': 'claves-compartir', 'cancelar un correo automatico': 'seg-cola', 'modo oscuro': 'inicio-accesibilidad',
        'como edito una clave': 'claves-editar', 'una persona pidio borrar sus datos': 'listas-solicitud-derechos', 'activar mi cuenta': 'acceso-activar',
    };
    for (const [q, exp] of Object.entries(cases)) assert.equal(clave(q), exp, q);
    assert.equal(clave('receta de pan amasado'), null);
    assert.equal(clave('cuanto cuesta el dolar hoy'), null);
});

test('búsqueda por perfil: un vendedor no recibe respuestas de administrador', { skip: !bank && 'php no disponible' }, () => {
    const vendedor = bank.filter((e) => e.perfiles.some((p) => ['todos', 'vendedor'].includes(p)) && (!e.modulo || ['claves', 'listas', 'calendario', 'ventas'].includes(e.modulo)));
    const r = H.search(H.buildIndex(vendedor), 'crear usuario nuevo');
    assert.notEqual(bank.find((b) => b.id === r.mejor?.id)?.clave, 'adm-invitar');
    assert.ok(!vendedor.some((e) => e.clave === 'cat-fichas'), 'cargar fichas es de supervisor');
    assert.ok(vendedor.some((e) => e.clave === 'cat-fichas-vendedor'));
});

test('formato de respuesta: pasos, viñetas, negrita y enlaces seguros', () => {
    const blocks = H.parseAnswer('Intro **clave**.\n\n1. Uno [Ir](/ventas)\n2. Dos [mal](javascript:alert(1))\n\n- a\n- b `x`\nfinal');
    assert.equal(blocks[0].t, 'p');
    assert.deepEqual(blocks[0].parts[1], { t: 'b', v: 'clave' });
    assert.equal(blocks[1].t, 'ol');
    assert.deepEqual(blocks[1].items[0][1], { t: 'a', v: 'Ir', href: '/ventas' });
    assert.deepEqual(blocks[1].items[1][1], { t: 'text', v: 'mal' }, 'javascript: no es enlace');
    assert.equal(blocks[2].t, 'ul');
    assert.equal(blocks[2].items[1][1].t, 'code');
    assert.equal(blocks[3].t, 'p');
    assert.equal(H.safeHref('//evil.com'), null);
    assert.equal(H.safeHref('https://s3.amazonaws.com/a.pdf'), 'https://s3.amazonaws.com/a.pdf');
    assert.equal(H.smallTalk('hola'), 'saludo');
    assert.equal(H.smallTalk('muchas gracias'), 'gracias');
    assert.equal(H.smallTalk('hola como creo una clave para zoom'), null);
});

test('sugerencias según la página', () => {
    const arts = [{ id: 1, categoria: 'Ventas', titulo: 'a', consultas: 0 }, { id: 2, categoria: 'Mis claves', titulo: 'b', consultas: 9 }, { id: 3, categoria: 'Cotizaciones y catálogo', titulo: 'c', consultas: 0 }];
    const cats = { 'Mis claves': ['/boveda'], Ventas: ['/ventas'], 'Cotizaciones y catálogo': ['/ventas#catalogo'] };
    assert.deepEqual(H.suggestionsFor(arts, '/boveda', cats).map((a) => a.id), [2, 1, 3]);
    assert.deepEqual(H.suggestionsFor(arts, '/ventas#catalogo', cats).map((a) => a.id), [1, 3, 2]);
});

test('panel de ayuda: abre, sugiere, responde, vota y registra lo que no sabe', async () => {
    const partial = readFileSync(new URL('resources/views/partials/ayuda.blade.php', ROOT), 'utf8').replace(/\{\{--[\s\S]*?--\}\}/g, '');
    const html = `<!DOCTYPE html><html><head><meta name="csrf-token" content="t"></head><body><button data-ayuda-open aria-expanded="false">Ayuda</button>${partial}</body></html>`;
    const vc = new VirtualConsole();
    vc.on('jsdomError', (e) => console.error(e));
    const dom = new JSDOM(html, { url: 'https://boveda.test/boveda', virtualConsole: vc });
    const w = dom.window;
    Object.assign(globalThis, { window: w, document: w.document, location: w.location });
    const sent = [];
    const articulos = [
        { id: 1, categoria: 'Mis claves', titulo: '¿Cómo comparto una clave?', variantes: ['compartir contraseña'], respuesta: '1. Abre [Mis claves](/boveda).\n2. Presiona **Compartir**.', orden: 1, consultas: 0 },
        { id: 2, categoria: 'Mis claves', titulo: '¿Cómo creo una clave?', variantes: ['nuevo producto'], respuesta: 'Presiona **Nuevo producto**.', orden: 2, consultas: 0 },
    ];
    globalThis.fetch = async (url, opts = {}) => {
        const body = opts.body ? JSON.parse(opts.body) : null;
        sent.push([url, body]);
        const res = url === '/api/ayuda' ? { nombre: 'Beto', perfiles: ['Todos'], categorias: { 'Mis claves': ['/boveda'] }, articulos, admin: false } : { ok: true };
        return { ok: true, status: 200, json: async () => res };
    };
    const m = await import(new URL('resources/js/ayuda-widget.js?t=1', ROOT).href);
    const d = w.document;
    await m.open();
    const panel = d.querySelector('[data-ayuda]');
    assert.equal(panel.hidden, false);
    assert.match(panel.textContent, /Hola Beto/);
    assert.ok([...panel.querySelectorAll('.chip')].some((c) => c.textContent === '¿Cómo comparto una clave?'), 'sugiere las de la página');

    const form = d.querySelector('[data-ayuda-form]');
    const ask = (q) => {
        form.elements.namedItem('q').value = q;
        form.dispatchEvent(new w.Event('submit', { cancelable: true, bubbles: true }));
    };
    ask('como comparto mi contraseña');
    await new Promise((r) => setTimeout(r, 10));
    const last = () => [...d.querySelectorAll('.ayuda-msg.bot')].at(-1);
    assert.equal(last().querySelector('.ayuda-title').textContent, '¿Cómo comparto una clave?');
    assert.equal(last().querySelector('ol li a').getAttribute('href'), '/boveda');
    assert.equal(last().querySelector('strong').textContent, 'Compartir');
    assert.ok(sent.some(([u, b]) => u === '/api/ayuda/consulta' && b.articulo === 1));
    last().querySelector('.ayuda-vote button').click();
    await new Promise((r) => setTimeout(r, 10));
    assert.ok(sent.some(([u, b]) => u === '/api/ayuda/1/voto' && b.util === true));

    ask('como facturo en el SII');
    await new Promise((r) => setTimeout(r, 10));
    assert.match(last().textContent, /No encontré/);
    assert.ok(sent.some(([u, b]) => u === '/api/ayuda/consulta' && b.texto === 'como facturo en el SII' && b.pagina === '/boveda'));

    ask('hola');
    await new Promise((r) => setTimeout(r, 10));
    assert.match(last().textContent, /En qué te ayudo/);
    d.querySelector('[data-ayuda-close]').click();
    assert.equal(panel.hidden, true);
});
