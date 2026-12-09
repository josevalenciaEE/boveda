// Formulario público del buzón (iframe en los sitios web): valida, cifra en el navegador y envía solo lo necesario.
// Ejecutar: node --test tests/js/
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { JSDOM, VirtualConsole } from 'jsdom';
import * as C from '../../resources/js/crypto/vault-crypto.js';

const ROOT = new URL('../../', import.meta.url);

function page(cfg) {
    const src = readFileSync(new URL('resources/views/buzon/formulario.blade.php', ROOT), 'utf8');
    const body = src.match(/<main[\s\S]*<\/main>/)[0]
        .replace(/\{\{--[\s\S]*?--\}\}/g, '')
        .replace(/@json\(\$config\)/g, JSON.stringify(cfg))
        .replace(/@if \(! \$config\['disponible'\]\) hidden @endif/g, cfg.disponible ? '' : 'hidden')
        .replace(/@if \(\$config\['disponible'\]\) hidden @endif/g, cfg.disponible ? 'hidden' : '')
        .replace(/\{\{[\s\S]*?\}\}/g, 'Empresa Demo');
    return `<!DOCTYPE html><html><body class="embed">${body}</body></html>`;
}

const until = async (fn, label, ms = 10000) => {
    const t0 = Date.now();
    while (Date.now() - t0 < ms) {
        try { if (await fn()) return; } catch {}
        await new Promise((r) => setTimeout(r, 20));
    }
    throw new Error(`timeout esperando: ${label}`);
};

test('formulario del buzón: valida, cifra para supervisores y organización, y no envía datos en claro', async () => {
    const pair = await C.generateKeyPair();
    const org = await C.generateKeyPair();
    const cfg = {
        sitio: 'ee', enviar_url: '/formulario/ee', disponible: true, token: 'tok',
        llaves: [{ id: '1', public_key: pair.publicKey }, { id: 'org', public_key: org.publicKey }],
        paises: { CL: 'Chile', PE: 'Perú' }, intereses: ['Licencias', 'Capacitación'], politica_url: 'https://efectoeducativo.cl/politicas-de-privacidad',
    };
    const vc = new VirtualConsole();
    const dom = new JSDOM(page(cfg), { url: 'https://boveda.test/formulario/ee', referrer: 'https://efectoeducativo.cl/contacto', virtualConsole: vc });
    const w = dom.window;
    const sent = [];
    const posted = [];
    Object.assign(globalThis, { window: w, document: w.document, Option: w.Option, ResizeObserver: class { observe() {} } });
    w.parent.postMessage = (m) => posted.push(m);
    globalThis.fetch = async (url, opts) => {
        sent.push({ url, body: opts.body });
        return { ok: true, status: 201, json: async () => ({ ok: true }) };
    };
    await import(new URL('resources/js/pages/formulario.js?t=1', ROOT).href);
    const d = w.document;
    const f = d.querySelector('[data-form]');
    const set = (n, v) => (f.elements.namedItem(n).value = v);

    assert.equal(d.querySelector('[data-policy-link]').href, cfg.politica_url);
    assert.equal(f.elements.namedItem('interes').tagName, 'SELECT', 'intereses configurados como lista');
    assert.ok([...f.elements.namedItem('pais').options].some((o) => o.value === 'XX'), 'opción Otro');
    assert.ok(posted.every((m) => m.buzonAltura === undefined || m.buzonAltura > 0), "solo informa alturas reales");

    const submit = () => f.dispatchEvent(new w.Event('submit', { cancelable: true, bubbles: true }));
    const st = () => f.querySelector('.status').textContent;
    submit();
    await until(() => /nombre/i.test(st()), 'pide nombre');
    set('nombre', 'Marta Soto');
    set('institucion', 'Colegio Los Andes');
    set('pais', 'CL');
    set('canal', 'whatsapp');
    submit();
    await until(() => /número/i.test(st()), 'pide WhatsApp para ese canal');
    set('whatsapp', '+56 9 8482 5787');
    set('correo', 'marta@losandes.cl');
    set('interes', 'Licencias');
    set('mensaje', 'Queremos una demo para 3 sedes');
    submit();
    await until(() => /política/i.test(st()), 'pide consentimiento');
    f.elements.namedItem('consentimiento').checked = true;
    submit();
    await until(() => !d.querySelector('[data-done]').hidden, 'gracias');
    assert.ok(f.hidden);

    assert.equal(sent.length, 1);
    const body = JSON.parse(sent[0].body);
    assert.deepEqual([body.pais, body.canal, body.dato, body.consentimiento, body.website, body.token], ['CL', 'whatsapp', '+56 9 8482 5787', true, '', 'tok']);
    assert.deepEqual(Object.keys(body.llaves).sort(), ['1', 'org']);
    for (const t of ['Marta', 'Los Andes', 'demo', 'marta@losandes.cl']) assert.ok(!sent[0].body.includes(t), `"${t}" no viaja en claro`);

    // la supervisora (y la organización) lo abren
    for (const [id, kp] of [['1', pair], ['org', org]]) {
        const key = await C.openSealed(kp.privateKey, body.llaves[id]);
        const data = await C.decryptJson(key, body.ciphertext, `inbox:${body.uuid}`);
        assert.deepEqual([data.nombre, data.institucion, data.correo, data.mensaje, data.pagina], ['Marta Soto', 'Colegio Los Andes', 'marta@losandes.cl', 'Queremos una demo para 3 sedes', 'https://efectoeducativo.cl/contacto']);
    }
});
