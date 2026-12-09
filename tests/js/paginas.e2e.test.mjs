// Prueba de extremo a extremo de las páginas (activación, bóveda, login, recuperación)
// con un DOM simulado (jsdom), el cifrado real y un backend falso en memoria.
// Requiere: npm i -D jsdom    ·    Ejecutar: node --test tests/js/
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { JSDOM, VirtualConsole } from 'jsdom';
import * as C from '../../resources/js/crypto/vault-crypto.js';

const ROOT = new URL('../../', import.meta.url);
const ITER = 100_000;
const CODE = '123456';
const PW = 'Mi-Frase-Maestra-Segura-2026';
const NEW_PW = 'Otra-Frase-Maestra-Segura-2027';

/* ───────── Blade mínimo → HTML ───────── */
function section(src, name) {
    const m = src.match(new RegExp(`@section\\('${name}'\\)([\\s\\S]*?)@endsection`));
    return m ? m[1] : '';
}
function blade(view, config) {
    const src = readFileSync(new URL(`resources/views/${view}.blade.php`, ROOT), 'utf8');
    const clean = (s) => s
        .replace(/\{\{--[\s\S]*?--\}\}/g, '')
        .replace(/@json\(\$config\)/g, JSON.stringify(config))
        .replace(/\{\{[\s\S]*?\}\}/g, 'X')
        .replace(/^\s*@(csrf|error|enderror)\b.*$/gm, '');
    return `<!DOCTYPE html><html><head><meta name="csrf-token" content="csrf-test"></head><body>
        <header class="topbar"><a class="brand"><span>Empresa Demo</span></a>${clean(section(src, 'topbar'))}</header>
        <main>${clean(section(src, 'content'))}</main></body></html>`;
}

/* ───────── Backend falso ───────── */
const server = { user: null, beto: null, current: 'admin', org: null, requests: [], items: new Map() };
const user = () => server.user;
const me = () => (server.current === 'admin' ? server.user : server.beto);
const people = () => ({ admin: { id: 1, name: 'Ana Admin', email: 'ana@empresa.cl', u: server.user }, beto: { id: 2, name: 'Beto Usuario', email: 'beto@empresa.cl', u: server.beto } });
const idOf = (who) => people()[who].id;
const whoIs = (id) => Object.keys(people()).find((k) => people()[k].id === Number(id));

function listItems() {
    const out = [];
    for (const it of server.items.values()) {
        if (it.owner === server.current) {
            out.push({ uuid: it.uuid, ciphertext: it.ciphertext, owner_key: it.owner_key, revision: it.revision, permission: 'owner',
                shares: [...it.access.entries()].map(([who, a]) => ({ user_id: idOf(who), name: people()[who].name, email: people()[who].email, active: true, public_key: people()[who].u.public_key, permission: a.permission })) });
        } else if (it.access.has(server.current)) {
            const a = it.access.get(server.current);
            out.push({ uuid: it.uuid, ciphertext: it.ciphertext, sealed_key: a.sealed_key, revision: it.revision, permission: a.permission, owner_name: people()[it.owner].name });
        }
    }
    return out;
}

function dynamic(method, url, b) {
    if (method === 'GET' && url === '/api/boveda/items') return [200, { items: listItems() }];
    if (method === 'POST' && url === '/api/boveda/items') {
        server.items.set(b.uuid, { uuid: b.uuid, owner: server.current, ciphertext: b.ciphertext, owner_key: b.owner_key, revision: 1, access: new Map() });
        return [201, { uuid: b.uuid, revision: 1 }];
    }
    if (method === 'GET' && url.split('?')[0] === '/api/boveda/destinatarios') {
        const others = Object.keys(people()).filter((k) => k !== server.current && people()[k].u);
        return [200, { recipients: others.map((k) => ({ user_id: idOf(k), name: people()[k].name, email: people()[k].email, public_key: people()[k].u.public_key })) }];
    }
    if (url === '/perfil/contrasena' || url === '/perfil/transferir' || (url === '/perfil' && method === 'DELETE')) {
        if (b.current_auth_key !== me().auth_key) return [422, { message: 'La contraseña maestra actual no es correcta.' }];
        if (url === '/perfil/contrasena') {
            const { current_auth_key, ...rest } = b;
            Object.assign(me(), rest);
            return [200, { ok: true }];
        }
        if (url === '/perfil/transferir') {
            const to = whoIs(b.recipient_id);
            const owned = [...server.items.values()].filter((i) => i.owner === server.current);
            assert.deepEqual(Object.keys(b.items).sort(), owned.map((i) => i.uuid).sort(), 'se transfieren todos los productos propios');
            for (const it of owned) {
                Object.assign(it, { owner: to, owner_key: b.items[it.uuid], revision: it.revision + 1 });
                it.access.delete(to);
            }
            return [200, { count: owned.length, recipient: people()[to].name }];
        }
        assert.equal(b.confirmacion, 'ELIMINAR');
        server.deleted = server.current;
        return [200, { redirect: '/login?cuenta=eliminada' }];
    }
    const m = url.match(/^\/api\/boveda\/items\/([^/]+)(?:\/(compartir|revocar|llave))?$/);
    if (!m) return null;
    const it = server.items.get(m[1]);
    if (!it) return [404, { message: 'El producto no existe.' }];
    if (method === 'PUT' && !m[2]) {
        if (b.revision !== it.revision) return [409, { message: 'conflicto', conflict: true }];
        Object.assign(it, { ciphertext: b.ciphertext, revision: it.revision + 1 });
        return [200, { revision: it.revision }];
    }
    if (method === 'DELETE') {
        server.items.delete(it.uuid);
        return [200, { ok: true }];
    }
    if (m[2] === 'llave') {
        assert.equal(it.owner, server.current);
        it.owner_key = b.owner_key;
        return [200, { ok: true }];
    }
    if (m[2] === 'compartir') {
        it.access.set(whoIs(b.user_id), { sealed_key: b.sealed_key, permission: b.permission });
        return [200, { ok: true }];
    }
    if (m[2] === 'revocar') {
        if (b.revision !== it.revision) return [409, { message: 'conflicto', conflict: true }];
        it.access.delete(whoIs(b.user_id));
        assert.deepEqual(Object.keys(b.shares).map(whoIs).sort(), [...it.access.keys()].sort(), 'llaves nuevas para quienes conservan acceso');
        for (const [id, sealed] of Object.entries(b.shares)) it.access.get(whoIs(id)).sealed_key = sealed;
        Object.assign(it, { ciphertext: b.ciphertext, owner_key: b.owner_key, revision: it.revision + 1 });
        return [200, { revision: it.revision }];
    }
    return null;
}

const routes = {
    'POST /activar/tok': (b) => {
        assert.equal(b.acepta_politica, true);
        server.user = { ...b };
        if (b.organization) server.org = b.organization;
        return [200, { qr: 'data:image/svg+xml;base64,PHN2Zy8+', secret: 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567' }];
    },
    'POST /activar/tok/2fa': (b) => (b.code === CODE ? [200, { redirect: '/boveda' }] : [422, { message: 'Código incorrecto.' }]),
    'POST /login/parametros': () => [200, { kdf_salt: user().kdf_salt, kdf_iterations: user().kdf_iterations }],
    'POST /login': (b) => (b.auth_key === user().auth_key ? [200, { next: 'two_factor' }] : [422, { message: 'Correo o contraseña maestra incorrectos.' }]),
    'POST /login/2fa': (b) => (b.code === CODE ? [200, { keys: keyMaterial(), redirect: '/boveda' }] : [422, { message: 'Código incorrecto.' }]),
    'GET /api/cuenta/llaves': () => [200, keyMaterial()],
    'POST /recuperar/rec/verificar': (b) => (b.code === CODE ? [200, { recovery_vault_key: user().recovery_vault_key }] : [422, { message: 'Código incorrecto.' }]),
    'POST /recuperar/rec': (b) => {
        Object.assign(server.user, b);
        return [200, { redirect: '/login' }];
    },
    'POST /recuperar/rec/ayuda': () => [200, { message: 'Avisamos al administrador.' }],
};
function keyMaterial() {
    const u = me();
    return { kdf_salt: u.kdf_salt, kdf_iterations: u.kdf_iterations, protected_vault_key: u.protected_vault_key, protected_private_key: u.protected_private_key, public_key: u.public_key };
}

/* ───────── Entorno de página ───────── */
let run = 0;
async function openPage(view, script, config = {}, storage = null) {
    const nav = [];
    const vc = new VirtualConsole();
    vc.on('jsdomError', (e) => {
        if (/navigation/i.test(e.message)) nav.push(true);
        else console.error(e);
    });
    const dom = new JSDOM(blade(view, config), { url: 'https://boveda.test/', virtualConsole: vc });
    const w = dom.window;
    if (storage) for (const [k, v] of Object.entries(storage)) w.sessionStorage.setItem(k, v);
    w.HTMLAnchorElement.prototype.click = function () {}; // descarga .txt
    w.confirm = () => true;
    Object.assign(globalThis, { window: w, document: w.document, sessionStorage: w.sessionStorage, confirm: () => true, Option: w.Option });
    const assigned = [];
    globalThis.fetch = async (url, opts = {}) => {
        const method = opts.method || 'GET';
        const body = opts.body ? JSON.parse(opts.body) : undefined;
        assert.equal(opts.headers['X-CSRF-TOKEN'], 'csrf-test', 'falta el token CSRF');
        server.requests.push({ method, url, raw: opts.body || '' });
        const handler = routes[`${method} ${url}`];
        const res = handler ? handler(body) : dynamic(method, url, body);
        assert.ok(res, `ruta no simulada: ${method} ${url}`);
        const [status, data] = res;
        return { ok: status < 400, status, json: async () => data };
    };
    await import(new URL(`resources/js/pages/${script}.js?run=${++run}`, ROOT).href);
    return { w, d: w.document, nav, assigned };
}

const until = async (fn, label, ms = 15000) => {
    const t0 = Date.now();
    while (Date.now() - t0 < ms) {
        try {
            if (await fn()) return;
        } catch {}
        await new Promise((r) => setTimeout(r, 20));
    }
    throw new Error(`timeout esperando: ${label}`);
};
const visible = (d, sel) => !d.querySelector(sel).hidden;
const submit = (w, form) => form.dispatchEvent(new w.Event('submit', { cancelable: true, bubbles: true }));
const statusText = (d) => d.querySelector('.status')?.textContent || '';
const cards = (d) => [...d.querySelectorAll('[data-items] .item')];
const cardFor = (d, name) => cards(d).find((c) => c.querySelector('[data-f="producto"]').textContent === name);
const setField = (form, name, value) => (form.elements.namedItem(name).value = value);

/* ───────── Flujo completo ───────── */
let recoveryKey;
let vaultStorage;

test('activación del administrador: contraseña → clave de recuperación → 2FA', async () => {
    const { w, d, nav } = await openPage('auth/activar', 'activar', {
        token: 'tok', kdf_iterations: ITER, create_organization_key: true, org_public_key: null, login_url: '/login',
    });
    const f = d.querySelector('[data-step="password"]');

    // contraseña débil → problemas visibles, nada se envía
    f.elements.namedItem('password').value = 'corta';
    f.elements.namedItem('password_confirmation').value = 'corta';
    submit(w, f);
    await until(() => !d.querySelector('.problems').hidden, 'problemas');
    assert.equal(server.requests.length, 0);

    f.elements.namedItem('password').value = PW;
    f.elements.namedItem('password_confirmation').value = PW;
    f.elements.namedItem('acepta_politica').checked = true;
    f.elements.namedItem('acepta_info_recuperacion').checked = true;
    submit(w, f);
    await until(() => visible(d, '[data-step="recovery"]'), 'paso clave de recuperación');

    recoveryKey = d.querySelector('[data-recovery-key]').textContent;
    assert.match(recoveryKey, /^([0-9A-Z]{4}-){7}[0-9A-Z]{4}$/);
    const cont = d.querySelector('[data-action="continue"]');
    assert.equal(cont.disabled, true, 'no se puede continuar sin confirmar que se guardó');
    const saved = d.querySelector('[data-saved]');
    saved.checked = true;
    saved.dispatchEvent(new w.Event('change'));
    assert.equal(cont.disabled, false);
    cont.click();
    await until(() => visible(d, '[data-step="two_factor"]'), 'paso 2FA');
    assert.ok(d.querySelector('[data-qr]').src.startsWith('data:image/svg+xml'));
    assert.equal(d.querySelector('[data-recovery-key]').textContent, '', 'la clave se borra de la pantalla');

    // el servidor recibió llaves, nunca la contraseña ni la clave de recuperación
    const sent = server.requests.map((r) => r.raw).join('\n');
    assert.ok(!sent.includes(PW));
    assert.ok(!sent.includes(C.normalizeRecoveryKey(recoveryKey)));
    assert.ok(server.org?.public_key && server.user.escrow_vault_key);

    const cf = d.querySelector('[data-step="two_factor"]');
    cf.elements.namedItem('code').value = '000000';
    submit(w, cf);
    await until(() => /incorrecto/i.test(statusText(d)), 'error de código');
    cf.elements.namedItem('code').value = CODE;
    submit(w, cf);
    await until(() => nav.length > 0, 'redirección a la bóveda');
    vaultStorage = { 'bv.vault': w.sessionStorage.getItem('bv.vault') };
    assert.ok(vaultStorage['bv.vault'], 'la llave de bóveda quedó en la pestaña');
});

test('bóveda: abre con la llave de la pestaña, bloquea y desbloquea con la contraseña', async () => {
    const { w, d } = await openPage('boveda/index', 'boveda', { keys_url: '/api/cuenta/llaves', auto_lock_minutes: 15 }, vaultStorage);
    await until(() => visible(d, '[data-state="unlocked"]'), 'bóveda desbloqueada');
    assert.equal(d.querySelector('[data-fingerprint]'), null, 'la huella propia ahora está en Mi perfil');

    d.querySelector('[data-action="lock"]').click();
    assert.ok(visible(d, '[data-state="locked"]'));
    assert.equal(w.sessionStorage.getItem('bv.vault'), null);

    const f = d.querySelector('[data-state="locked"]');
    f.elements.namedItem('password').value = 'Contrasena-Equivocada-1';
    submit(w, f);
    await until(() => /no es correcta/i.test(f.querySelector('.status').textContent), 'error de desbloqueo');
    f.elements.namedItem('password').value = PW;
    submit(w, f);
    await until(() => visible(d, '[data-state="unlocked"]'), 'desbloqueo');
    assert.ok(w.sessionStorage.getItem('bv.vault'));
    d.querySelector('[data-action="lock"]').click(); // detiene el temporizador de autobloqueo
});

test('productos: crear, buscar, editar, compartir, revocar y eliminar', async () => {
    // segunda cuenta (activa) para compartir
    const beto = await C.createAccount({ password: 'Beto-Frase-Segura-2026', salt: C.newSaltB64(), iterations: ITER, orgPublicKey: server.org.public_key });
    server.beto = { ...beto.payload };
    const betoPriv = await C.openPrivateKey(beto.vaultKey, beto.payload.protected_private_key, 'private-key');
    server.current = 'admin';

    const { w, d } = await openPage('boveda/index', 'boveda', { keys_url: '/api/cuenta/llaves', auto_lock_minutes: 15 }, vaultStorage);
    await until(() => visible(d, '[data-state="unlocked"]'), 'bóveda abierta');
    await until(() => !d.querySelector('[data-empty]').hidden, 'bóveda vacía');

    // crear
    d.querySelector('[data-action="new"]').click();
    assert.ok(visible(d, '[data-panel="editor"]'));
    const ed = d.querySelector('[data-editor]');
    setField(ed, 'producto', 'Zoom');
    setField(ed, 'usuario', 'ana@empresa.cl');
    d.querySelector('[data-action="generate"]').click();
    const pass = ed.elements.namedItem('contrasena').value;
    assert.equal(pass.length, 20);
    setField(ed, 'url', 'https://zoom.us');
    setField(ed, 'comentario', 'Cuenta Pro');
    submit(w, ed);
    await until(() => cards(d).length === 1, 'tarjeta creada');
    assert.ok(d.querySelector('[data-panel="editor"]').hidden);
    const stored = [...server.items.values()][0];
    assert.ok(!stored.ciphertext.includes('Zoom') && !stored.ciphertext.includes(pass), 'el servidor solo ve el sobre cifrado');
    const card = cardFor(d, 'Zoom');
    assert.equal(card.querySelector('[data-f="contrasena"]').textContent, '••••••••');
    card.querySelector('[data-act="toggle"]').click();
    assert.equal(card.querySelector('[data-f="contrasena"]').textContent, pass);
    assert.equal(card.querySelector('[data-f="url"]').getAttribute('href'), 'https://zoom.us');

    // URL peligrosa rechazada
    d.querySelector('[data-action="new"]').click();
    setField(ed, 'producto', 'Malo');
    setField(ed, 'url', 'javascript:alert(1)');
    submit(w, ed);
    await until(() => /https:\/\//.test(ed.querySelector('.status').textContent), 'error de URL');
    d.querySelector('[data-panel="editor"] [data-action="close"]').click();

    // segundo producto y búsqueda
    d.querySelector('[data-action="new"]').click();
    setField(ed, 'producto', 'Banco Estado');
    setField(ed, 'contrasena', 'clave-banco');
    submit(w, ed);
    await until(() => cards(d).length === 2, 'dos productos');
    const search = d.querySelector('[data-search]');
    search.value = 'banco';
    search.dispatchEvent(new w.Event('input'));
    assert.equal(cards(d).length, 1);
    search.value = '';
    search.dispatchEvent(new w.Event('input'));
    assert.equal(cards(d).length, 2);

    // editar
    cardFor(d, 'Zoom').querySelector('[data-act="edit"]').click();
    assert.equal(ed.elements.namedItem('comentario').value, 'Cuenta Pro');
    setField(ed, 'comentario', 'Cuenta Pro anual');
    submit(w, ed);
    await until(() => cardFor(d, 'Zoom')?.querySelector('[data-f="comentario"]').textContent === 'Cuenta Pro anual', 'comentario editado');
    assert.equal(stored.revision, 2);

    // comentario largo: se recorta en la tabla y "Ver más" abre la ficha completa
    const largo = 'Línea 1 del comentario\nLínea 2\nLínea 3 con datos de licencia ' + 'x'.repeat(200);
    cardFor(d, 'Banco Estado').querySelector('[data-act="edit"]').click();
    setField(ed, 'comentario', largo);
    submit(w, ed);
    await until(() => !cardFor(d, 'Banco Estado')?.querySelector('[data-more]').hidden, 'botón Ver más');
    assert.ok(cardFor(d, 'Zoom').querySelector('[data-more]').hidden, 'comentario corto sin Ver más');
    cardFor(d, 'Banco Estado').querySelector('[data-more]').click();
    assert.ok(visible(d, '[data-panel="detail"]'));
    const det = d.querySelector('[data-detail]');
    assert.equal(det.querySelector('[data-f="comentario-full"]').textContent, largo);
    det.querySelector('[data-act="toggle"]').click();
    assert.equal(det.querySelector('[data-f="contrasena"]').textContent, 'clave-banco');
    det.querySelector('[data-action="close"]').click();
    assert.ok(!visible(d, '[data-panel="detail"]'));
    assert.equal(det.querySelector('[data-f="contrasena"]').textContent, '', 'la ficha se vacía al cerrar');

    // compartir con Beto (ver y editar)
    cardFor(d, 'Zoom').querySelector('[data-act="share"]').click();
    await until(() => visible(d, '[data-panel="share"]'), 'panel compartir');
    const sf = d.querySelector('[data-share-form]');
    sf.elements.namedItem('user_id').value = '2';
    sf.elements.namedItem('permission').value = 'edit';
    submit(w, sf);
    await until(() => d.querySelectorAll('[data-share-list] li').length === 1, 'Beto con acceso');
    const access = stored.access.get('beto');
    assert.equal(access.permission, 'edit');
    const betoKey = await C.openSharedItemKey(betoPriv, access.sealed_key);
    assert.equal((await C.readItem(betoKey, stored.uuid, stored.ciphertext)).contrasena, pass, 'Beto descifra con su propia llave');

    // revocar: rota la llave, la anterior ya no sirve
    d.querySelector('[data-share-list] [data-act="revoke"]').click();
    await until(() => d.querySelectorAll('[data-share-list] li').length === 0, 'acceso revocado');
    assert.equal(stored.access.size, 0);
    assert.equal(stored.revision, 3);
    await assert.rejects(C.readItem(betoKey, stored.uuid, stored.ciphertext));
    d.querySelector('[data-panel="share"] [data-action="close"]').click();

    // compartir "Banco Estado" solo lectura y verlo como Beto
    cardFor(d, 'Banco Estado').querySelector('[data-act="share"]').click();
    await until(() => visible(d, '[data-panel="share"]'), 'panel compartir 2');
    sf.elements.namedItem('user_id').value = '2';
    sf.elements.namedItem('permission').value = 'view';
    submit(w, sf);
    await until(() => d.querySelectorAll('[data-share-list] li').length === 1, 'compartido solo lectura');
    d.querySelector('[data-panel="share"] [data-action="close"]').click();

    // eliminar Zoom
    cardFor(d, 'Zoom').querySelector('[data-act="delete"]').click();
    await until(() => cards(d).length === 1, 'Zoom eliminado');
    d.querySelector('[data-action="lock"]').click();
    assert.equal(cards(d).length, 0, 'al bloquear se borra lo descifrado del DOM');

    // vista de Beto
    server.current = 'beto';
    const betoStorage = { 'bv.vault': C.toB64(await C.exportSymKey(beto.vaultKey)) };
    const b = await openPage('boveda/index', 'boveda', { keys_url: '/api/cuenta/llaves', auto_lock_minutes: 15 }, betoStorage);
    await until(() => cards(b.d).length === 1, 'Beto ve el producto compartido');
    const shared = cardFor(b.d, 'Banco Estado');
    assert.match(shared.querySelector('[data-f="badge"]').textContent, /Ana Admin · solo lectura/);
    assert.ok(shared.querySelector('[data-act="edit"]').hidden && shared.querySelector('[data-act="delete"]').hidden && shared.querySelector('[data-act="share"]').hidden);
    shared.querySelector('[data-act="toggle"]').click();
    assert.equal(shared.querySelector('[data-f="contrasena"]').textContent, 'clave-banco');
    b.d.querySelector('[data-action="lock"]').click();
    server.current = 'admin';
});

test('inicio de sesión: contraseña incorrecta, luego correcta + 2FA', async () => {
    const { w, d, nav } = await openPage('auth/login', 'login');
    const f = d.querySelector('[data-step="password"]');
    f.elements.namedItem('email').value = 'ana@empresa.cl';
    f.elements.namedItem('password').value = 'Otra-Contrasena-Cualquiera-9';
    submit(w, f);
    await until(() => /incorrectos/.test(statusText(d)), 'error de contraseña');
    assert.ok(visible(d, '[data-step="password"]'));

    f.elements.namedItem('password').value = PW;
    submit(w, f);
    await until(() => visible(d, '[data-step="two_factor"]'), 'paso 2FA');
    assert.equal(f.elements.namedItem('password').value, '', 'la contraseña se borra del formulario');

    const cf = d.querySelector('[data-step="two_factor"]');
    cf.elements.namedItem('code').value = CODE;
    submit(w, cf);
    await until(() => nav.length > 0, 'redirección');
    const vk = await C.importSymKey(C.fromB64(w.sessionStorage.getItem('bv.vault')));
    // la llave guardada abre la llave privada del usuario
    await C.openPrivateKey(vk, server.user.protected_private_key, 'private-key');
});

test('recuperación: 2FA → clave de recuperación → contraseña nueva → clave nueva', async () => {
    const oldVault = await (async () => {
        const { wrapKey } = await C.deriveFromPassword(PW, server.user.kdf_salt, ITER);
        return C.exportSymKey((await C.unlockVault(wrapKey, server.user)).vaultKey);
    })();

    const { w, d, nav } = await openPage('auth/recuperar', 'recuperar', { token: 'rec', kdf_iterations: ITER, login_url: '/login' });
    const v = d.querySelector('[data-step="verify"]');
    v.elements.namedItem('code').value = CODE;
    submit(w, v);
    await until(() => visible(d, '[data-step="reset"]'), 'paso reset');

    const r = d.querySelector('[data-step="reset"]');
    r.elements.namedItem('recovery_key').value = C.generateRecoveryKey();
    r.elements.namedItem('password').value = NEW_PW;
    r.elements.namedItem('password_confirmation').value = NEW_PW;
    submit(w, r);
    await until(() => /no es correcta/.test(statusText(d)), 'clave de recuperación incorrecta');

    r.elements.namedItem('recovery_key').value = recoveryKey.toLowerCase().replace(/-/g, ' '); // tolera minúsculas y espacios
    r.elements.namedItem('password').value = NEW_PW;
    r.elements.namedItem('password_confirmation').value = NEW_PW;
    submit(w, r);
    await until(() => visible(d, '[data-step="new_recovery"]'), 'nueva clave de recuperación');
    const newKey = d.querySelector('[data-recovery-key]').textContent;
    assert.notEqual(newKey, recoveryKey);

    const saved = d.querySelector('[data-saved]');
    saved.checked = true;
    saved.dispatchEvent(new w.Event('change'));
    d.querySelector('[data-action="finish"]').click();
    await until(() => nav.length > 0, 'redirección al login');

    // la contraseña nueva abre la MISMA llave de bóveda; la antigua ya no
    const { authKey, wrapKey } = await C.deriveFromPassword(NEW_PW, server.user.kdf_salt, ITER);
    assert.equal(authKey, server.user.auth_key);
    assert.deepEqual(await C.exportSymKey((await C.unlockVault(wrapKey, server.user)).vaultKey), oldVault);
    const old = await C.deriveFromPassword(PW, server.user.kdf_salt, ITER);
    await assert.rejects(C.unlockVault(old.wrapKey, server.user));
    // y la nueva clave de recuperación funciona
    await C.recoverWithRecoveryKey(newKey, server.user.recovery_vault_key);
    assert.ok(!server.requests.map((x) => x.raw).join('').includes(NEW_PW));
});

test('recuperación sin clave: solicita ayuda al administrador', async () => {
    const { d } = await openPage('auth/recuperar', 'recuperar', { token: 'rec', kdf_iterations: ITER, login_url: '/login' });
    d.querySelector('[data-action="help"]').click();
    await until(() => visible(d, '[data-step="help"]'), 'paso ayuda');
    assert.match(d.querySelector('[data-help-message]').textContent, /administrador/);
});

test('mi perfil: cambiar contraseña, transferir la bóveda y eliminar la cuenta', async () => {
    server.current = 'admin';
    const PERFIL_CFG = { keys_url: '/api/cuenta/llaves', items_url: '/api/boveda/items', recipients_url: '/api/boveda/destinatarios', kdf_iterations: ITER, login_url: '/login' };
    const THIRD = 'Tercera-Frase-Maestra-2028';
    const vaultBefore = await (async () => {
        const { wrapKey } = await C.deriveFromPassword(NEW_PW, server.user.kdf_salt, ITER);
        return C.exportSymKey((await C.unlockVault(wrapKey, server.user)).vaultKey);
    })();

    const { w, d } = await openPage('perfil/index', 'perfil', PERFIL_CFG);
    const pwSec = d.querySelector('[data-section="password"]');
    const pf = pwSec.querySelector('[data-step="password"]');

    // contraseña actual incorrecta
    setField(pf, 'current', 'No-Es-La-Contrasena-1');
    setField(pf, 'password', THIRD);
    setField(pf, 'password_confirmation', THIRD);
    submit(w, pf);
    await until(() => /no es correcta/.test(pwSec.querySelector('.status').textContent), 'contraseña actual incorrecta');

    // correcta → clave de recuperación nueva → confirmar
    setField(pf, 'current', NEW_PW);
    setField(pf, 'password', THIRD);
    setField(pf, 'password_confirmation', THIRD);
    submit(w, pf);
    await until(() => !pwSec.querySelector('[data-step="recovery"]').hidden, 'nueva clave de recuperación');
    const newRecovery = pwSec.querySelector('[data-recovery-key]').textContent;
    const saved = pwSec.querySelector('[data-saved]');
    saved.checked = true;
    saved.dispatchEvent(new w.Event('change'));
    pwSec.querySelector('[data-action="continue"]').click();
    await until(() => /cambió/.test(pwSec.querySelector('.status').textContent), 'contraseña cambiada');
    const { wrapKey } = await C.deriveFromPassword(THIRD, server.user.kdf_salt, ITER);
    assert.deepEqual(await C.exportSymKey((await C.unlockVault(wrapKey, server.user)).vaultKey), vaultBefore, 'misma bóveda, contraseña nueva');
    await C.recoverWithRecoveryKey(newRecovery, server.user.recovery_vault_key);
    assert.ok(!server.requests.map((r) => r.raw).join('').includes(THIRD));

    // transferir la bóveda a Beto
    const trSec = d.querySelector('[data-section="transfer"]');
    const tf = trSec.querySelector('[data-transfer-form]');
    await until(() => tf.elements.namedItem('recipient_id').options.length > 1, 'destinatarios cargados');
    tf.elements.namedItem('recipient_id').value = '2';
    setField(tf, 'current', THIRD);
    tf.elements.namedItem('entiendo').checked = true;
    submit(w, tf);
    await until(() => /Se transfirieron 1 producto/.test(trSec.textContent), 'transferencia confirmada');
    const banco = [...server.items.values()].find((i) => i.owner === 'beto');
    assert.ok(banco && !C.isWrappedOwnerKey(banco.owner_key), 'la llave llega sellada para el nuevo dueño');
    assert.equal(banco.access.size, 0, 'Beto ya no figura como invitado: ahora es dueño');

    // Beto abre su bóveda: el producto es suyo y la llave se normaliza
    server.current = 'beto';
    const betoKeys = server.beto;
    const betoVault = await (async () => {
        const { wrapKey: wk } = await C.deriveFromPassword('Beto-Frase-Segura-2026', betoKeys.kdf_salt, ITER);
        return (await C.unlockVault(wk, betoKeys)).vaultKey;
    })();
    const b = await openPage('boveda/index', 'boveda', { keys_url: '/api/cuenta/llaves', auto_lock_minutes: 15 }, { 'bv.vault': C.toB64(await C.exportSymKey(betoVault)) });
    await until(() => cards(b.d).length === 1 && C.isWrappedOwnerKey(banco.owner_key), 'producto transferido y llave normalizada');
    const row = cardFor(b.d, 'Banco Estado');
    assert.ok(!row.querySelector('[data-act="edit"]').hidden && !row.querySelector('[data-act="share"]').hidden, 'Beto ahora puede editar y compartir');
    b.d.querySelector('[data-action="lock"]').click();

    // Beto elimina su cuenta
    const p2 = await openPage('perfil/index', 'perfil', PERFIL_CFG, { 'bv.vault': 'x' });
    const delSec = p2.d.querySelector('[data-section="delete"]');
    const df = delSec.querySelector('[data-delete-form]');
    const btn = df.querySelector('.btn-destroy');
    setField(df, 'current', 'Beto-Frase-Segura-2026');
    df.dispatchEvent(new p2.w.Event('input'));
    assert.ok(btn.disabled, 'sin escribir ELIMINAR el botón sigue deshabilitado');
    setField(df, 'confirmacion', 'ELIMINAR');
    df.dispatchEvent(new p2.w.Event('input'));
    assert.ok(!btn.disabled);
    submit(p2.w, df);
    await until(() => p2.nav.length > 0, 'redirección tras eliminar');
    assert.equal(server.deleted, 'beto');
    assert.equal(p2.w.sessionStorage.getItem('bv.vault'), null, 'se borra la llave de la pestaña');
    server.current = 'admin';
});

test('estilos: el atributo hidden siempre oculta (evita mostrar todos los pasos a la vez)', () => {
    const css = readFileSync(new URL('resources/css/app.css', ROOT), 'utf8');
    assert.match(css, /\[hidden\]\s*\{\s*display:\s*none\s*!important;?\s*\}/);
});
