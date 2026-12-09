// Prueba de extremo a extremo de "Bases de datos internas" con jsdom, cifrado real y un backend falso.
// Ejecutar: node --test tests/js/
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { JSDOM, VirtualConsole } from 'jsdom';
import * as C from '../../resources/js/crypto/vault-crypto.js';
import * as L from '../../resources/js/crypto/lists-crypto.js';

const ROOT = new URL('../../', import.meta.url);
const ITER = 100_000;
const PW_ANA = 'Frase-Maestra-De-Ana-2026';
const PW_BETO = 'Frase-Maestra-De-Beto-2026';
const CFG = { keys_url: '/api/cuenta/llaves', recipients_url: '/api/boveda/destinatarios', auto_lock_minutes: 15, max_records: 20000, batch: 500 };

function blade(view, config) {
    const src = readFileSync(new URL(`resources/views/${view}.blade.php`, ROOT), 'utf8');
    const sec = (name) => src.match(new RegExp(`@section\\('${name}'\\)([\\s\\S]*?)@endsection`))?.[1] ?? '';
    const clean = (s) => s.replace(/\{\{--[\s\S]*?--\}\}/g, '').replace(/@json\(\$config\)/g, JSON.stringify(config)).replace(/\{\{[\s\S]*?\}\}/g, 'X');
    return `<!DOCTYPE html><html><head><meta name="csrf-token" content="csrf-test"></head><body>
        <header class="topbar"><a class="brand"><span>Empresa Demo</span></a>${clean(sec('topbar'))}</header>
        <main>${clean(sec('content'))}</main></body></html>`;
}

/* ───────── cuentas y backend en memoria ───────── */
const S = { users: {}, current: 'ana', lists: new Map(), requests: [] };
const ID = { ana: 1, beto: 2 };
const NAMES = { ana: 'Ana Admin', beto: 'Beto Usuario' };
const who = (id) => Object.keys(ID).find((k) => ID[k] === Number(id));

async function account(name, pw, orgPublicKey) {
    const salt = C.newSaltB64();
    const { payload, vaultKey } = await C.createAccount({ password: pw, salt, iterations: ITER, orgPublicKey, createOrganizationKey: !orgPublicKey });
    S.users[name] = { ...payload, vaultKey };
    return payload;
}

function listsFor(me) {
    const out = [];
    for (const l of S.lists.values()) {
        const base = { uuid: l.uuid, meta_ciphertext: l.meta_ciphertext, revision: l.revision, record_count: l.records.size, updated_at: '2026-10-19T12:00:00Z' };
        if (l.owner === me) {
            out.push({ ...base, owner_key: l.owner_key, permission: 'owner',
                shares: [...l.access.entries()].map(([w, a]) => ({ user_id: ID[w], name: NAMES[w], email: `${w}@empresa.cl`, active: true, public_key: S.users[w].public_key, permission: a.permission })) });
        } else if (l.access.has(me)) {
            const a = l.access.get(me);
            out.push({ ...base, sealed_key: a.sealed_key, permission: a.permission, owner_name: NAMES[l.owner] });
        }
    }
    return out;
}

function handle(method, url, b) {
    const me = S.current;
    if (url.startsWith('/api/solicitudes') && globalThis.__handleSolicitudes) return globalThis.__handleSolicitudes(method, url, b);
    if (url === '/api/cuenta/llaves') {
        const u = S.users[me];
        return [200, { kdf_salt: u.kdf_salt, kdf_iterations: u.kdf_iterations, protected_vault_key: u.protected_vault_key, protected_private_key: u.protected_private_key, public_key: u.public_key }];
    }
    if (url === '/api/boveda/destinatarios') {
        return [200, { recipients: Object.keys(ID).filter((k) => k !== me).map((k) => ({ user_id: ID[k], name: NAMES[k], email: `${k}@empresa.cl`, public_key: S.users[k].public_key })) }];
    }
    if (url === '/api/listas' && method === 'GET') return [200, { lists: listsFor(me) }];
    if (url === '/api/listas' && method === 'POST') {
        assert.match(b.meta_ciphertext, /^v1\./);
        S.lists.set(b.uuid, { uuid: b.uuid, owner: me, meta_ciphertext: b.meta_ciphertext, owner_key: b.owner_key, revision: 1, records: new Map(), access: new Map(), exports: [] });
        return [201, { uuid: b.uuid, revision: 1 }];
    }
    const m = url.match(/^\/api\/listas\/([^/]+)(?:\/(.+))?$/);
    if (!m) return null;
    const l = S.lists.get(m[1]);
    const perm = !l ? null : l.owner === me ? 'owner' : l.access.get(me)?.permission;
    if (!perm) return [404, { message: 'La lista no existe.' }];
    const need = (p) => (p === 'owner' ? perm === 'owner' : p === 'edit' ? perm !== 'view' : true);
    const deny = [403, { message: 'Tienes acceso de solo lectura a esta lista.' }];
    const sub = m[2];
    if (!sub && method === 'PUT') {
        if (!need('edit')) return deny;
        if (b.revision !== l.revision) return [409, { message: 'conflicto', conflict: true }];
        Object.assign(l, { meta_ciphertext: b.meta_ciphertext, revision: l.revision + 1 });
        return [200, { revision: l.revision }];
    }
    if (!sub && method === 'DELETE') {
        if (!need('owner')) return deny;
        S.lists.delete(l.uuid);
        return [200, { ok: true }];
    }
    if (sub === 'registros' && method === 'GET') return [200, { records: [...l.records.entries()].map(([uuid, ciphertext]) => ({ uuid, ciphertext, updated_at: null })) }];
    if (sub === 'registros' && method === 'POST') {
        if (!need('edit')) return deny;
        assert.ok(b.records.length <= 500, 'lotes de máximo 500');
        let created = 0;
        for (const r of b.records) {
            if (!l.records.has(r.uuid)) created++;
            l.records.set(r.uuid, r.ciphertext);
        }
        return [200, { created, updated: b.records.length - created, total: l.records.size }];
    }
    if (sub === 'registros/eliminar') {
        if (!need('edit')) return deny;
        let deleted = 0;
        for (const u of b.uuids) deleted += l.records.delete(u) ? 1 : 0;
        return [200, { deleted, total: l.records.size }];
    }
    if (sub === 'llave') {
        assert.equal(l.owner, me);
        l.owner_key = b.owner_key;
        return [200, { ok: true }];
    }
    if (sub === 'exportada') {
        l.exports.push(b);
        return [200, { ok: true }];
    }
    if (sub === 'compartir') {
        if (!need('owner')) return deny;
        l.access.set(who(b.user_id), { sealed_key: b.sealed_key, permission: b.permission });
        return [200, { ok: true }];
    }
    if (sub === 'revocar') {
        if (!need('owner')) return deny;
        l.access.delete(who(b.user_id));
        return [200, { ok: true }];
    }
    return null;
}

/* ───────── página ───────── */
let run = 0;
const downloads = [];
let previous = null;
async function openPage(as, unlockedWith = null) {
    previous?.querySelector('[data-action="lock"]')?.click(); // detiene el autobloqueo de la página anterior
    S.current = as;
    const vc = new VirtualConsole();
    vc.on('jsdomError', (e) => { if (!/navigation/i.test(e.message)) console.error(e); });
    const dom = new JSDOM(blade('listas/index', CFG), { url: 'https://boveda.test/bases-de-datos', virtualConsole: vc });
    const w = dom.window;
    if (unlockedWith) w.sessionStorage.setItem('bv.vault', C.toB64(await C.exportSymKey(unlockedWith)));
    w.HTMLAnchorElement.prototype.click = function () {};
    w.confirm = () => true;
    Object.assign(globalThis, { window: w, document: w.document, sessionStorage: w.sessionStorage, Option: w.Option });
    globalThis.URL.createObjectURL = (blob) => {
        downloads.push(blob);
        return 'blob:test';
    };
    globalThis.URL.revokeObjectURL = () => {};
    globalThis.fetch = async (url, opts = {}) => {
        const method = opts.method || 'GET';
        const body = opts.body ? JSON.parse(opts.body) : undefined;
        S.requests.push(opts.body || '');
        const res = handle(method, url, body);
        assert.ok(res, `ruta no simulada: ${method} ${url}`);
        return { ok: res[0] < 400, status: res[0], json: async () => res[1] };
    };
    await import(new URL(`resources/js/pages/listas.js?run=${++run}`, ROOT).href);
    previous = w.document;
    return { w, d: w.document };
}

const until = async (fn, label, ms = 15000) => {
    const t0 = Date.now();
    while (Date.now() - t0 < ms) {
        try { if (await fn()) return; } catch {}
        await new Promise((r) => setTimeout(r, 20));
    }
    throw new Error(`timeout esperando: ${label}`);
};
const submit = (w, form) => form.dispatchEvent(new w.Event('submit', { cancelable: true, bubbles: true }));
const shown = (d, sel) => !d.querySelector(sel).hidden;
const rowsText = (d) => [...d.querySelectorAll('[data-records] tr')].map((tr) => tr.textContent);
const panelStatus = (d, name) => d.querySelector(`[data-panel="${name}"] .status`).textContent;

test('bases de datos: crear, registrar, importar, exportar, compartir y quitar acceso', async () => {
    const ana = await account('ana', PW_ANA, null);
    await account('beto', PW_BETO, ana.organization.public_key);

    /* desbloquear con la contraseña maestra */
    let { w, d } = await openPage('ana');
    await until(() => shown(d, '[data-state="locked"]'), 'pantalla bloqueada');
    const lock = d.querySelector('[data-state="locked"]');
    lock.elements.namedItem('password').value = PW_ANA;
    submit(w, lock);
    await until(() => shown(d, '[data-state="unlocked"]') && shown(d, '[data-lists-empty]'), 'vista vacía');

    /* crear una base con un campo personalizado y datos legales opcionales */
    d.querySelector('[data-action="new-list"]').click();
    const lf = d.querySelector('[data-list-form]');
    submit(w, lf);
    await until(() => /nombre/i.test(panelStatus(d, 'list-editor')), 'nombre obligatorio');
    lf.elements.namedItem('nombre').value = 'Clientes premium';
    lf.elements.namedItem('conservar_hasta').value = '2020-01-01';
    lf.elements.namedItem('base_licitud').value = 'Consentimiento del titular';
    d.querySelector('[data-action="add-field"]').click();
    d.querySelector('.custom-row [data-cf="label"]').value = 'Plan contratado';
    d.querySelector('.custom-row [data-cf="type"]').value = 'select';
    d.querySelector('.custom-row [data-cf="options"]').value = 'Oro, Plata';
    submit(w, lf);
    await until(() => shown(d, '[data-view="list"]') && shown(d, '[data-records-empty]'), 'lista abierta');
    assert.equal(d.querySelector('[data-list-name]').textContent, 'Clientes premium');
    assert.ok(shown(d, '[data-retention-warning]'), 'aviso de plazo vencido');
    assert.match(d.querySelector('[data-list-legal]').textContent, /Consentimiento/);
    const [list] = S.lists.values();
    assert.ok(!list.meta_ciphertext.includes('Clientes'), 'el nombre viaja cifrado');

    /* registro por formulario, con validación */
    d.querySelector('[data-action="new-record"]').click();
    const rf = d.querySelector('[data-record-form]');
    const heads = [...d.querySelectorAll('[data-record-fields] .field span')].map((s) => s.textContent);
    assert.ok(heads.includes('Plan contratado'), 'campo personalizado presente');
    assert.equal(heads.at(-1), 'Comentarios', 'comentarios siempre al final');
    rf.elements.namedItem('nombre').value = 'Ana';
    rf.elements.namedItem('correo').value = 'no-es-correo';
    submit(w, rf);
    await until(() => /correo no es válido/i.test(panelStatus(d, 'record-editor')), 'error de correo');
    rf.elements.namedItem('correo').value = 'ana.perez@cliente.cl';
    rf.elements.namedItem('comentarios').value = 'Prefiere WhatsApp';
    [...rf.elements].find((e) => e.name.startsWith('c_')).value = 'Oro';
    submit(w, rf);
    await until(() => rowsText(d).length === 1, 'registro en la tabla');
    assert.match(rowsText(d)[0], /ana\.perez@cliente\.cl/);

    /* importar por pegado: 1 duplicado (mismo correo) + 2 nuevos + columna nueva */
    d.querySelector('[data-action="import"]').click();
    d.querySelector('[data-paste]').value = 'Nombre\tCorreo\tRUT\tCanal\nAna P\tANA.PEREZ@cliente.cl\t\tA\nBruno\tbruno@x.cl\t12.345.678-5\tB\nCarla\tcarla@x.cl\t\tC';
    d.querySelector('[data-action="analyze"]').click();
    await until(() => shown(d, '[data-import-step="map"]'), 'paso de emparejamiento');
    const selects = [...d.querySelectorAll('[data-map] select')].map((s) => s.value);
    assert.deepEqual(selects, ['nombre', 'correo', 'rut', '__new__']);
    assert.match(d.querySelector('[data-import-summary]').textContent, /3 registros.*1 posible duplicado.*1 campo nuevo/);
    d.querySelector('[data-action="do-import"]').click();
    await until(() => rowsText(d).length === 3, 'importación');
    const all = rowsText(d).join('\n');
    assert.match(all, /12\.345\.678-5/);
    assert.ok(!all.includes('Ana P'), 'el duplicado se omitió');
    assert.ok([...d.querySelectorAll('[data-records-head] th')].some((th) => th.textContent === 'Canal'), 'columna nueva');

    /* búsqueda + exportar CSV de los filtrados */
    const search = d.querySelector('[data-records-search]');
    search.value = 'bruno';
    search.dispatchEvent(new w.Event('input'));
    assert.equal(rowsText(d).length, 1);
    d.querySelector('[data-action="export"]').click();
    const ef = d.querySelector('[data-export-form]');
    ef.querySelector('input[name=alcance][value=filtrados]').checked = true;
    downloads.length = 0;
    submit(w, ef);
    await until(() => list.exports.length === 1, 'exportación registrada');
    const csv = await downloads[0].text();
    assert.match(csv, /Bruno/);
    assert.ok(!csv.includes('Carla'));
    assert.deepEqual(list.exports[0], { formato: 'csv', cantidad: 1 });
    search.value = '';
    search.dispatchEvent(new w.Event('input'));

    /* PDF de todos */
    d.querySelector('[data-action="export"]').click();
    ef.querySelector('input[name=formato][value=pdf]').checked = true;
    submit(w, ef);
    await until(() => list.exports.length === 2, 'pdf');
    assert.equal(new TextDecoder().decode((await downloads.at(-1).arrayBuffer()).slice(0, 5)), '%PDF-');

    /* compartir con Beto (solo ver) */
    d.querySelector('[data-action="share-list"]').click();
    await until(() => shown(d, '[data-panel="share"]'), 'panel compartir');
    const sf = d.querySelector('[data-share-form]');
    sf.elements.namedItem('user_id').value = String(ID.beto);
    sf.elements.namedItem('permission').value = 'view';
    submit(w, sf);
    await until(() => list.access.has('beto') && d.querySelectorAll('[data-share-list] li').length === 1, 'compartida');

    /* nada en claro llegó al servidor */
    const sent = S.requests.join('\n');
    for (const secret of ['Clientes premium', 'ana.perez', 'Bruno', 'Prefiere WhatsApp', PW_ANA]) assert.ok(!sent.includes(secret), `servidor vio: ${secret}`);

    /* Beto: ve y exporta, pero no edita */
    ({ w, d } = await openPage('beto', S.users.beto.vaultKey));
    await until(() => d.querySelectorAll('[data-lists] tr').length === 1, 'lista compartida visible');
    assert.match(d.querySelector('[data-lists] tr').textContent, /De Ana Admin · solo lectura/);
    w.location.hash = `#lista/${list.uuid}`;
    await until(() => rowsText(d).length === 3, 'registros descifrados por Beto');
    for (const a of ['new-record', 'import', 'edit-list', 'share-list', 'delete-list']) assert.ok(d.querySelector(`[data-action="${a}"]`).hidden, `${a} oculto`);
    assert.ok(!d.querySelector('[data-action="export"]').hidden);

    /* Ana quita el acceso: Beto deja de verla */
    S.current = 'ana';
    handle('POST', `/api/listas/${list.uuid}/revocar`, { user_id: ID.beto });
    ({ w, d } = await openPage('beto', S.users.beto.vaultKey));
    await until(() => shown(d, '[data-lists-empty]'), 'sin listas tras revocar');

    /* Ana elimina registros seleccionados y luego la lista */
    ({ w, d } = await openPage('ana', S.users.ana.vaultKey));
    await until(() => d.querySelectorAll('[data-lists] tr').length === 1, 'listas de Ana');
    w.location.hash = `#lista/${list.uuid}`;
    await until(() => rowsText(d).length === 3, 'lista de Ana');
    const cb = d.querySelector('[data-records] input[type=checkbox]');
    cb.checked = true;
    cb.dispatchEvent(new w.Event('change', { bubbles: true }));
    assert.ok(shown(d, '[data-bulk]'));
    d.querySelector('[data-action="bulk-delete"]').click();
    await until(() => rowsText(d).length === 2 && list.records.size === 2, 'registro eliminado');
    d.querySelector('[data-action="delete-list"]').click();
    await until(() => S.lists.size === 0 && shown(d, '[data-view="lists"]'), 'lista eliminada');
    d.querySelector('[data-action="lock"]').click();
});

test('la llave de una lista transferida (sellada con RSA) se re-envuelve al abrir', async () => {
    const listKey = await C.generateSymKey();
    const uuid = crypto.randomUUID();
    const meta_ciphertext = await L.encryptMeta(listKey, uuid, { nombre: 'Base comprada', campos: [] });
    const owner_key = await L.sealListKey(listKey, S.users.beto.public_key);
    S.lists.set(uuid, { uuid, owner: 'beto', meta_ciphertext, owner_key, revision: 2, records: new Map(), access: new Map(), exports: [] });
    const { d } = await openPage('beto', S.users.beto.vaultKey);
    await until(() => C.isWrappedOwnerKey(S.lists.get(uuid).owner_key), 'llave normalizada');
    assert.match(d.querySelector('[data-lists] tr').textContent, /Base comprada/);
    d.querySelector('[data-action="lock"]').click();
});

test('derechos del titular: buscar en todas las bases, suprimir, anexo cifrado, certificado y exclusión al importar', async () => {
    if (!S.users.ana) {
        const ana = await account('ana', PW_ANA, null);
        await account('beto', PW_BETO, ana.organization.public_key);
    }
    /* bases con la misma persona: una de Beto y una de Ana */
    const mkList = async (owner, nombre, rows) => {
        const listKey = await C.generateSymKey();
        const uuid = crypto.randomUUID();
        const meta = { nombre, campos: [] };
        const records = new Map();
        for (const values of rows) {
            const r = crypto.randomUUID();
            records.set(r, await L.encryptRecord(listKey, uuid, r, values));
        }
        S.lists.set(uuid, {
            uuid, owner, revision: 1, records, access: new Map(), exports: [],
            meta_ciphertext: await L.encryptMeta(listKey, uuid, meta),
            owner_key: await L.wrapOwnListKey(S.users[owner].vaultKey, uuid, listKey),
        });
        return uuid;
    };
    const feria = await mkList('beto', 'Feria escolar', [
        { nombre: 'Juan', apellido: 'Pérez', correo: 'JUAN@x.cl ', telefono: '+56 9 1111 2222' },
        { nombre: 'Marta', correo: 'marta@x.cl' },
    ]);
    await mkList('ana', 'Clientes 2026', [{ nombre: 'Juan Pérez', correo: 'juan@x.cl' }]);

    /* solicitud registrada (estado del servidor simulado) */
    const SOL = {
        folio: 'SOL-2026-0001', tipo: 'supresion', tipo_label: 'Supresión', titular: { nombre: 'Juan Pérez', correo: 'juan@x.cl' },
        canal: 'correo', recibida_el: '2026-11-01', vence_el: '2026-12-01', dias_restantes: 26, prorrogada: false,
        reviews: { ana: { estado: 'pendiente' }, beto: { estado: 'pendiente' } }, certificados: 0, eliminados: [],
    };
    const payload = () => ({ folio: SOL.folio, tipo: SOL.tipo, tipo_label: SOL.tipo_label, titular: SOL.titular, canal: SOL.canal, recibida_el: SOL.recibida_el, vence_el: SOL.vence_el, dias_restantes: SOL.dias_restantes, prorrogada: false });
    const base = handle;
    // rutas de solicitudes sobre el backend simulado
    globalThis.__handleSolicitudes = (method, url, b) => {
        const me = S.current;
        if (url === '/api/solicitudes' && method === 'GET') {
            return [200, {
                admin: me === 'ana',
                mias: [{ ...payload(), mi_estado: SOL.reviews[me].estado }],
                exclusiones: [{ folio: SOL.folio, tipo: SOL.tipo, titular: SOL.titular }],
                admins: [{ id: ID.ana, name: NAMES.ana, public_key: S.users.ana.public_key }],
                ...(me === 'ana' ? { todas: [{ ...payload(), estado: 'abierta', revisiones: Object.entries(SOL.reviews).map(([k, r]) => ({ user_id: ID[k], nombre: NAMES[k], estado: r.estado, resumen: r.resumen ?? null, revisado_el: r.estado === 'pendiente' ? null : '2026-11-05T12:00:00Z', tiene_anexo: !!r.anexo })) }] } : {}),
            }];
        }
        if (url === `/api/solicitudes/${SOL.folio}/revision`) {
            SOL.reviews[me] = { ...b };
            return [200, { ok: true }];
        }
        if (url === `/api/solicitudes/${SOL.folio}/anexos`) {
            return [200, { anexos: Object.entries(SOL.reviews).filter(([, r]) => r.anexo).map(([k, r]) => ({ user_id: ID[k], nombre: NAMES[k], anexo: r.anexo, llave: r.anexo_llaves[ID.ana] })) }];
        }
        if (url === `/api/solicitudes/${SOL.folio}/certificado`) {
            SOL.certificados++;
            return [200, { ok: true }];
        }
        return null;
    };
    Object.assign(CFG, { solicitudes_url: '/api/solicitudes', tipos_solicitud: { supresion: 'Supresión' }, canales_solicitud: { correo: 'Correo' }, empresa: { nombre: 'Empresa Demo', rut: '76.000.000-0' } });

    /* Beto: tiene una revisión pendiente, busca en sus bases y suprime */
    Object.assign(CFG, { user_id: ID.beto, user_name: NAMES.beto, is_admin: false });
    S.requests.length = 0;
    let { w, d } = await openPage('beto', S.users.beto.vaultKey);
    await until(() => d.querySelector('[data-requests-pill]').textContent === '1' && !d.querySelector('[data-requests-pill]').hidden, 'aviso de solicitud pendiente');
    w.location.hash = '#solicitudes';
    await until(() => shown(d, '[data-view="requests"]') && d.querySelector('[data-review]'), 'mis revisiones');
    assert.ok(d.querySelector('[data-admin-requests]').hidden, 'Beto no administra solicitudes');
    d.querySelector('[data-review]').click();
    await until(() => shown(d, '[data-view="people"]') && d.querySelectorAll('[data-people-results] tbody tr').length === 1, 'coincidencia encontrada');
    assert.match(d.querySelector('[data-people-results]').textContent, /Feria escolar/);
    assert.match(d.querySelector('[data-people-results]').textContent, /JUAN@x\.cl/);
    assert.ok(!d.querySelector('[data-people-results]').textContent.includes('Marta'), 'Marta no coincide');
    assert.ok(d.querySelector('[data-people-results] tbody input[type=checkbox]').checked, 'coincidencia por correo se marca sola');
    d.querySelector('[data-action="people-delete"]').click();
    await until(() => S.lists.get(feria).records.size === 1 && /Sin coincidencias/.test(d.querySelector('[data-people-status]').textContent), 'registro suprimido en el servidor');
    assert.ok(S.requests.some((r) => r.includes('"solicitud":"SOL-2026-0001"')), 'la eliminación queda ligada al folio');
    d.querySelector('[data-action="finish-review"]').click();
    await until(() => SOL.reviews.beto.estado === 'procesado', 'revisión registrada');
    const { bases_revisadas, ...resto } = SOL.reviews.beto.resumen;
    assert.ok(bases_revisadas >= 1);
    assert.deepEqual(resto, { coincidencias: 1, rectificados: 0, eliminados: 1, exportados: 0, solo_lectura: 0 });
    assert.match(SOL.reviews.beto.anexo, /^v1\./);
    assert.deepEqual(Object.keys(SOL.reviews.beto.anexo_llaves), [String(ID.ana)], 'anexo sellado solo para administradores');
    const sent = S.requests.join('\n');
    for (const secret of ['Pérez', '1111 2222', 'Feria escolar']) assert.ok(!sent.includes(secret), `el servidor vio: ${secret}`);
    d.querySelector('[data-action="lock"]').click();

    /* Ana (administradora): certificado con el anexo descifrado en su navegador */
    Object.assign(CFG, { user_id: ID.ana, user_name: NAMES.ana, is_admin: true });
    ({ w, d } = await openPage('ana', S.users.ana.vaultKey));
    w.location.hash = '#solicitudes';
    await until(() => !d.querySelector('[data-admin-requests]').hidden && d.querySelector('[data-request-action="certificate"]'), 'tabla de solicitudes');
    assert.match(d.querySelector('[data-requests-rows]').textContent, /1 de 2/);
    downloads.length = 0;
    d.querySelector('[data-request-action="certificate"]').click();
    await until(() => SOL.certificados === 1 && downloads.length === 1, 'certificado descargado');
    const pdf = new TextDecoder('latin1').decode(await downloads[0].arrayBuffer());
    assert.ok(pdf.startsWith('%PDF-'));
    for (const t of ['SOL-2026-0001', 'Feria escolar', 'JUAN@x.cl', 'Beto Usuario', 'Ana Admin']) assert.ok(pdf.includes(t), `el certificado incluye ${t}`);

    /* lista de exclusión: al importar, Juan no vuelve a entrar */
    w.location.hash = '';
    await until(() => d.querySelectorAll('[data-lists] tr').length >= 1, 'listas de Ana');
    const clientes = [...S.lists.values()].find((l) => l.owner === 'ana');
    w.location.hash = `#lista/${clientes.uuid}`;
    await until(() => rowsText(d).length === 1, 'base de Ana abierta');
    d.querySelector('[data-action="import"]').click();
    d.querySelector('[data-paste]').value = 'Nombre\tCorreo\nJuan P\tjuan@X.cl\nNueva\tnueva@x.cl';
    d.querySelector('[data-action="analyze"]').click();
    await until(() => shown(d, '[data-import-step="map"]'), 'emparejamiento');
    assert.match(d.querySelector('[data-import-summary]').textContent, /supresión u oposición/);
    d.querySelector('[data-action="do-import"]').click();
    await until(() => clientes.records.size === 2, 'importación sin la persona excluida');
    d.querySelector('[data-action="lock"]').click();
    void base;
});
