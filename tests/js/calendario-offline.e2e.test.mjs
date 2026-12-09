// Subtareas y trabajo sin conexión, de punta a punta: jsdom + cifrado real + IndexedDB simulado + servidor falso.
// Ejecutar: node --test tests/js/
import 'fake-indexeddb/auto';
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { JSDOM, VirtualConsole } from 'jsdom';
import * as C from '../../resources/js/crypto/vault-crypto.js';
import * as K from '../../resources/js/crypto/calendar-crypto.js';
import * as D from '../../resources/js/data/calendar.js';

const ROOT = new URL('../../', import.meta.url);
const ENGINE = new URL('public/offline/sync-engine.js', ROOT).href;
const ITER = 100_000;
const ID = { ana: 1, beto: 2 };
const NAMES = { ana: 'Ana Admin', beto: 'Beto Usuario' };
const who = (id) => Object.keys(ID).find((k) => ID[k] === Number(id));
const NET = { down: false };

function blade(config) {
    const src = readFileSync(new URL('resources/views/calendario/index.blade.php', ROOT), 'utf8');
    const sec = (name) => src.match(new RegExp(`@section\\('${name}'\\)([\\s\\S]*?)@endsection`))?.[1] ?? '';
    const clean = (s) => s.replace(/\{\{--[\s\S]*?--\}\}/g, '').replace(/@json\(\$config\)/g, JSON.stringify(config)).replace(/\{\{[\s\S]*?\}\}/g, 'X');
    return `<!DOCTYPE html><html><head><meta name="csrf-token" content="csrf-test"></head><body>
        <header class="topbar">${clean(sec('topbar'))}</header><main>${clean(sec('content'))}</main></body></html>`;
}

/* ───────── servidor falso ───────── */
const S = { users: {}, cals: new Map(), tasks: new Map(), files: new Map(), devices: new Map(), ops: new Map(), mails: [], requests: [] };

async function account(name, orgPublicKey) {
    const { payload, vaultKey } = await C.createAccount({ password: `Frase-Maestra-De-${name}-2026`, salt: C.newSaltB64(), iterations: ITER, orgPublicKey, createOrganizationKey: !orgPublicKey });
    S.users[name] = { ...payload, vaultKey };
    return payload;
}
const calOf = (u) => [...S.cals.values()].find((c) => c.owner === u);
const permFor = (cal, u) => (cal.owner === u ? 'owner' : cal.access.get(u)?.permission ?? null);
const visible = (t, me) => permFor(S.cals.get(t.calendar), me) || t.assignees.has(me);
const keysOf = (me) => {
    const u = S.users[me];
    return { kdf_salt: u.kdf_salt, kdf_iterations: u.kdf_iterations, protected_vault_key: u.protected_vault_key, protected_private_key: u.protected_private_key, public_key: u.public_key };
};

function payload(t, me) {
    const cal = S.cals.get(t.calendar);
    const perm = permFor(cal, me);
    const edit = perm === 'owner' || perm === 'edit';
    const kids = [...S.tasks.values()].filter((x) => x.parent === t.uuid);
    return {
        uuid: t.uuid, calendar: cal.uuid, agenda_owner: NAMES[cal.owner], parent: t.parent ?? null,
        subtasks: !t.parent && perm ? { total: kids.length, open: kids.filter((k) => !D.CLOSED.has(k.status)).length } : null,
        starts_at: t.starts_at, ends_at: t.ends_at, all_day: t.all_day, status: t.status, status_changed_at: t.status_changed_at,
        overdue: false, revision: t.revision, ciphertext: t.ciphertext, calendar_key: perm ? t.calendar_key : null,
        sealed_key: t.assignees.get(me) ?? null, created_by: { id: ID[t.created_by], name: NAMES[t.created_by] },
        assignees: [...t.assignees.keys()].map((u) => ({ user_id: ID[u], name: NAMES[u] })), attachments: t.attachments,
        can: { edit, status: edit || t.assignees.has(me), subtasks: edit && !t.parent }, via: perm ? 'agenda' : 'responsable',
    };
}

function createTask(me, b, at = new Date().toISOString()) {
    const parent = b.parent ? S.tasks.get(b.parent) : null;
    const calendar = parent ? parent.calendar : b.calendar;
    const perm = permFor(S.cals.get(calendar), me);
    if (perm !== 'owner' && perm !== 'edit') return [403, { message: 'No puedes agregar tareas en esta agenda.' }];
    if (parent?.parent) return [422, { message: 'Solo un nivel de subtareas.' }];
    S.tasks.set(b.uuid, {
        uuid: b.uuid, calendar, parent: parent?.uuid ?? null, created_by: me, starts_at: b.starts_at, ends_at: b.ends_at, all_day: b.all_day,
        status: b.status, status_changed_at: at, ciphertext: b.ciphertext, calendar_key: b.calendar_key, revision: 1,
        assignees: new Map(Object.entries(b.assignees).map(([id, k]) => [who(id), k])), attachments: [],
    });
    return [201, { uuid: b.uuid, revision: 1 }];
}

function setStatus(me, t, status, at) {
    if (t.status === status) return;
    if (at && t.status_changed_at && Date.parse(t.status_changed_at) > Date.parse(at)) return 'older';
    S.mails.push({ by: me, task: t.uuid, from: t.status, to: status, offline: !!at });
    Object.assign(t, { status, status_changed_at: at ?? new Date().toISOString(), revision: t.revision + 1 });
}

function updateTask(t, b) {
    if (b.revision !== t.revision) return false;
    if (b.status !== t.status) Object.assign(t, { status_changed_at: new Date().toISOString() });
    Object.assign(t, { starts_at: b.starts_at, ends_at: b.ends_at, all_day: b.all_day, status: b.status, ciphertext: b.ciphertext, calendar_key: b.calendar_key, revision: t.revision + 1,
        assignees: new Map(Object.entries(b.assignees).map(([id, k]) => [who(id), k])) });
    return true;
}

async function handle(method, url, b, headers) {
    const path = url.split('?')[0];
    // ─── API de sincronización (token del dispositivo) ───
    if (path.startsWith('/api/sync/')) {
        const dev = S.devices.get((headers.Authorization || '').replace('Bearer ', ''));
        if (!dev) return [401, { message: 'no vinculado' }];
        const me = dev.user;
        if (path === '/api/sync/calendario' && method === 'GET') {
            const own = calOf(me);
            return [200, {
                server_time: new Date().toISOString(),
                window: { desde: new Date(Date.now() - 864e5).toISOString(), hasta: new Date(Date.now() + 8 * 864e5).toISOString() },
                me: { id: ID[me], name: NAMES[me] }, keys: keysOf(me),
                own: own ? { uuid: own.uuid, meta_ciphertext: own.meta, owner_key: own.owner_key, revision: 1 } : null,
                shared: [], recipients: Object.keys(S.users).filter((k) => k !== me).map((k) => ({ user_id: ID[k], name: NAMES[k], email: `${k}@x.cl`, public_key: S.users[k].public_key })),
                tasks: [...S.tasks.values()].filter((t) => visible(t, me)).map((t) => payload(t, me)),
                device: { uuid: dev.uuid, name: dev.name, expires_at: dev.expires_at },
            }];
        }
        if (path === '/api/sync/calendario' && method === 'POST') {
            const results = [];
            for (const op of b.ops) {
                if (S.ops.has(op.op_id)) {
                    results.push(S.ops.get(op.op_id));
                    continue;
                }
                let r;
                const t = S.tasks.get(op.uuid);
                if (op.type === 'task.create') {
                    const [code, res] = createTask(me, { ...op.data, uuid: op.uuid }, op.at);
                    r = code < 300 ? { status: 'ok', task: payload(S.tasks.get(op.uuid), me) } : { status: 'forbidden', message: res.message };
                } else if (!t || !visible(t, me)) {
                    r = op.type === 'task.delete' ? { status: 'ok' } : { status: 'missing', message: 'La tarea ya no existe.' };
                } else if (op.type === 'task.update') {
                    const wasStatus = t.status;
                    r = updateTask(t, op.data) ? { status: 'ok', task: payload(t, me) } : { status: 'conflict', message: 'Otra persona la cambió.', task: payload(t, me) };
                    if (r.status === 'ok' && wasStatus !== t.status) S.mails.push({ by: me, task: t.uuid, from: wasStatus, to: t.status, offline: true });
                } else if (op.type === 'task.status') {
                    setStatus(me, t, op.data.status, op.at);
                    r = { status: 'ok', task: payload(t, me) };
                } else if (op.type === 'task.delete') {
                    S.tasks.delete(t.uuid);
                    r = { status: 'ok' };
                }
                r = { op_id: op.op_id, ...r };
                S.ops.set(op.op_id, r);
                results.push(r);
            }
            return [200, { results }];
        }
        let m = path.match(/^\/api\/sync\/adjuntos\/([^/]+)$/);
        if (m && method === 'POST') {
            const t = S.tasks.get(m[1]);
            if (!t) return [404, { message: 'La tarea ya no existe.' }];
            const uuid = b.get('uuid');
            if (!t.attachments.some((a) => a.uuid === uuid)) {
                const bytes = new Uint8Array(await b.get('archivo').arrayBuffer());
                S.files.set(uuid, bytes);
                t.attachments.push({ uuid, meta_ciphertext: b.get('meta_ciphertext'), size: bytes.length, expires_at: new Date(Date.now() + 14 * 864e5).toISOString(), uploaded_by: ID[me] });
            }
            return [201, t.attachments.at(-1)];
        }
        if (m && method === 'GET') return [200, S.files.get(m[1]), true];
        if (path === '/api/sync/dispositivo' && method === 'DELETE') {
            S.devices.delete((headers.Authorization || '').replace('Bearer ', ''));
            return [200, { ok: true }];
        }
        return null;
    }

    // ─── API web (sesión) ───
    const me = S.current;
    if (path === '/api/cuenta/llaves') return [200, keysOf(me)];
    if (path === '/api/boveda/destinatarios') return [200, { recipients: Object.keys(S.users).filter((k) => k !== me).map((k) => ({ user_id: ID[k], name: NAMES[k], email: `${k}@x.cl`, public_key: S.users[k].public_key })) }];
    if (path === '/api/calendario' && method === 'GET') {
        const own = calOf(me);
        return [200, { own: own ? { uuid: own.uuid, meta_ciphertext: own.meta, owner_key: own.owner_key, revision: 1, shares: [] } : null, shared: [], invitations: [], digest: false }];
    }
    if (path === '/api/calendario' && method === 'POST') {
        S.cals.set(b.uuid, { uuid: b.uuid, owner: me, meta: b.meta_ciphertext, owner_key: b.owner_key, access: new Map() });
        return [201, { uuid: b.uuid, revision: 1 }];
    }
    if (path === '/api/calendario/dispositivos') {
        if (b.code !== '123456') return [422, { message: 'Código incorrecto.' }];
        const token = `tok-${S.devices.size + 1}-${me}`;
        const dev = { uuid: crypto.randomUUID(), user: me, name: b.name, expires_at: new Date(Date.now() + 30 * 864e5).toISOString() };
        S.devices.set(token, dev);
        return [201, { token, device: { uuid: dev.uuid, name: dev.name, expires_at: dev.expires_at }, user_id: ID[me] }];
    }
    if (path === '/api/calendario/tareas' && method === 'GET') return [200, { tasks: [...S.tasks.values()].filter((t) => visible(t, me)).map((t) => payload(t, me)) }];
    if (path === '/api/calendario/tareas' && method === 'POST') return createTask(me, b);
    const m = path.match(/^\/api\/calendario\/tareas\/([^/]+)(?:\/(estado))?$/);
    if (m) {
        const t = S.tasks.get(m[1]);
        if (!t || !visible(t, me)) return [404, { message: 'La tarea no existe.' }];
        if (method === 'GET') return [200, { task: payload(t, me), subtasks: [...S.tasks.values()].filter((x) => x.parent === t.uuid && visible(x, me)).map((x) => payload(x, me)) }];
        if (m[2]) {
            setStatus(me, t, b.status);
            return [200, { status: t.status, revision: t.revision }];
        }
        if (method === 'PUT') return updateTask(t, b) ? [200, { revision: t.revision }] : [409, { message: 'conflicto', conflict: true }];
    }
    return null;
}

/* ───────── páginas ───────── */
let run = 0;
let previous = null;
const downloads = [];
const nav = { onLine: true, userAgent: 'test' };
Object.defineProperty(globalThis, 'navigator', { value: nav, configurable: true, writable: true });

async function openPage(as, { renderedAt = Math.floor(Date.now() / 1000), view = 'list' } = {}) {
    previous?.querySelector('[data-action="lock"]')?.click();
    S.current = as;
    const cfg = {
        keys_url: '/api/cuenta/llaves', recipients_url: '/api/boveda/destinatarios', auto_lock_minutes: 15, me: ID[as], me_name: NAMES[as],
        rendered_at: renderedAt, engine_url: ENGINE,
        adjuntos: { dias: 14, max_mb: 10, max_por_tarea: 5, extensiones: ['pdf', 'png', 'jpg', 'txt'] },
    };
    const vc = new VirtualConsole();
    vc.on('jsdomError', (e) => { if (!/navigation/i.test(e.message)) console.error(e); });
    const dom = new JSDOM(blade(cfg), { url: 'https://boveda.test/calendario', virtualConsole: vc });
    const w = dom.window;
    w.sessionStorage.setItem('bv.vault', C.toB64(await C.exportSymKey(S.users[as].vaultKey)));
    w.localStorage.setItem('bv.cal.prefs', JSON.stringify({ view }));
    w.HTMLAnchorElement.prototype.click = function () {};
    S.confirms = [];
    w.confirm = (msg) => (S.confirms.push(msg), true);
    Object.assign(globalThis, { window: w, document: w.document, sessionStorage: w.sessionStorage, localStorage: w.localStorage, Option: w.Option, history: w.history });
    globalThis.URL.createObjectURL = (blob) => (downloads.push(blob), 'blob:test');
    globalThis.URL.revokeObjectURL = () => {};
    globalThis.fetch = async (url, opts = {}) => {
        if (NET.down) throw new TypeError('Failed to fetch');
        const method = opts.method || 'GET';
        const isForm = opts.body instanceof FormData;
        const body = isForm ? opts.body : opts.body ? JSON.parse(opts.body) : undefined;
        if (!isForm && opts.body) S.requests.push(opts.body);
        const res = await handle(method, url, body, opts.headers ?? {});
        assert.ok(res, `ruta no simulada: ${method} ${url}`);
        const [status, data, binary] = res;
        return { ok: status < 400, status, json: async () => data, arrayBuffer: async () => (binary ? data.buffer.slice(data.byteOffset, data.byteOffset + data.byteLength) : new ArrayBuffer(0)) };
    };
    await import(new URL(`resources/js/pages/calendario.js?run=${++run}`, ROOT).href);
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
const chips = (d) => [...d.querySelectorAll('[data-cal-view] .task-chip')];
const chipFor = (d, title) => chips(d).find((c) => c.textContent.includes(title));
const toastText = (d) => d.querySelector('[data-toast]').textContent;
const engine = () => import(ENGINE);
const tomorrow = (h) => {
    const t = new Date();
    return new Date(t.getFullYear(), t.getMonth(), t.getDate() + 1, h, 0);
};
async function serverData(uuid, as = 'ana') {
    const t = S.tasks.get(uuid);
    const p = payload(t, as);
    const privateKey = await C.openPrivateKey(S.users[as].vaultKey, S.users[as].protected_private_key, 'private-key');
    const cal = S.cals.get(t.calendar);
    const calKey = p.calendar_key ? await K.openOwnCalendarKey(S.users[cal.owner].vaultKey, cal.uuid, cal.owner_key) : null;
    const key = await K.openTaskKey({ calKey, calUuid: cal.uuid, taskUuid: uuid, calendarKey: p.calendar_key, sealedKey: p.sealed_key, privateKey });
    return { key, data: await K.decryptTask(key, uuid, t.ciphertext) };
}

function fillTask(d, { titulo, fecha, hora, notas }) {
    const f = d.querySelector('[data-task-form]');
    if (titulo !== undefined) f.elements.namedItem('titulo').value = titulo;
    if (fecha) f.elements.namedItem('fecha').value = D.ymd(fecha);
    if (hora) f.elements.namedItem('hora').value = hora;
    if (notas !== undefined) f.elements.namedItem('notas').value = notas;
    return f;
}

test('subtareas, dispositivo vinculado, trabajo sin conexión y sincronización con fusión', async () => {
    const ana = await account('ana', null);
    await account('beto', ana.organization.public_key);

    /* ── 1. Ana crea la tarea principal y una subtarea para Beto ── */
    let { w, d } = await openPage('ana');
    await until(() => shown(d, '[data-state="unlocked"]') && calOf('ana'), 'agenda');
    d.querySelector('[data-action="new-task"]').click();
    await until(() => shown(d, '[data-panel="task"]'), 'editor');
    let f = fillTask(d, { titulo: 'Reunión con el colegio', fecha: tomorrow(14), hora: '14:00' });
    submit(w, f);
    await until(() => S.tasks.size === 1 && chipFor(d, 'Reunión con el colegio'), 'tarea principal');
    const parentUuid = [...S.tasks.keys()][0];

    chipFor(d, 'Reunión con el colegio').click();
    await until(() => shown(d, '[data-subtasks-box]') && !d.querySelector('[data-action="add-subtask"]').hidden, 'caja de subtareas');
    d.querySelector('[data-action="add-subtask"]').click();
    await until(() => d.querySelector('[data-task-heading]').textContent === 'Nueva subtarea', 'editor de subtarea');
    assert.equal(d.querySelector('[data-open-parent]').textContent, 'Reunión con el colegio');
    assert.equal(d.querySelector('[data-task-form] [name="hora"]').value, '12:00', 'por defecto 2 horas antes');
    assert.ok(d.querySelector('[data-calendar-field]').hidden, 'hereda la agenda');
    f = fillTask(d, { titulo: 'Crear presentación', notas: 'Usar la plantilla nueva' });
    d.querySelector(`[data-assignee="${ID.beto}"]`).checked = true;
    submit(w, f);
    await until(() => S.tasks.size === 2 && d.querySelectorAll('[data-subtasks] li').length === 1, 'subtarea creada y vuelve a la principal');
    const subUuid = [...S.tasks.values()].find((t) => t.parent).uuid;
    assert.equal(S.tasks.get(subUuid).parent, parentUuid);
    assert.match(d.querySelector('[data-subtasks-progress]').textContent, /0 de 1/);
    assert.equal((await serverData(subUuid)).data.principal.titulo, 'Reunión con el colegio', 'copia cifrada del título principal');

    // finalizar la principal con una subtarea abierta: avisa y permite
    d.querySelector('[data-task-form] [name="status"]').value = 'finalizada';
    submit(w, d.querySelector('[data-task-form]'));
    await until(() => S.tasks.get(parentUuid).status === 'finalizada', 'principal finalizada');
    assert.match(S.confirms.at(-1), /1 subtarea\(s\) sin finalizar/);

    /* ── 2. Beto ve solo la subtarea, con el título de la principal ── */
    ({ w, d } = await openPage('beto'));
    await until(() => chips(d).length === 1, 'Beto ve la subtarea');
    assert.match(chips(d)[0].textContent, /↳ Crear presentación/);
    assert.match(chips(d)[0].textContent, /Parte de: Reunión con el colegio/);
    chips(d)[0].click();
    await until(() => shown(d, '[data-parent-line]'), 'línea Parte de');
    assert.ok(d.querySelector('[data-subtasks-box]').hidden, 'una subtarea no tiene subtareas');
    d.querySelector('[data-open-parent]').click();
    await until(() => /No tienes acceso a la tarea principal/.test(toastText(d)), 'sin acceso a la principal');

    /* ── 3. Ana vincula este dispositivo (2FA) y descarga sus tareas ── */
    ({ w, d } = await openPage('ana'));
    await until(() => chips(d).length === 2, 'Ana en línea');
    d.querySelector('[data-panel="settings"] [data-action="sync-panel"]').click();
    await until(() => shown(d, '[data-panel="sync"]') && shown(d, '[data-link-form]'), 'formulario de vinculación');
    const lf = d.querySelector('[data-link-form]');
    lf.elements.namedItem('name').value = 'Android de Ana';
    lf.elements.namedItem('code').value = '000000';
    submit(w, lf);
    await until(() => /Código incorrecto/.test(d.querySelector('[data-panel="sync"] .status').textContent), 'código incorrecto');
    lf.elements.namedItem('code').value = '123456';
    submit(w, lf);
    await until(() => /2 tarea\(s\) guardadas/.test(d.querySelector('[data-panel="sync"] .status').textContent), 'vinculado y descargado');
    const E = await engine();
    assert.equal((await E.localTasks()).length, 2);
    const stored = JSON.stringify(await E.localTasks()) + JSON.stringify(await E.snapshot());
    for (const secret of ['Reunión con el colegio', 'Crear presentación', 'plantilla']) assert.ok(!stored.includes(secret), `el dispositivo guardó en claro: ${secret}`);
    assert.ok(shown(d, '[data-sync-pill]'));

    /* ── 4. Sin señal: abre la app (copia guardada de la página) y trabaja ── */
    NET.down = true;
    nav.onLine = false;
    ({ w, d } = await openPage('ana', { renderedAt: Math.floor(Date.now() / 1000) - 3600 }));
    await until(() => chips(d).length === 2, 'tareas desde el dispositivo, sin red');
    assert.match(d.querySelector('[data-cal-count]').textContent, /Sin conexión: tienes las tareas del/);
    assert.match(d.querySelector('[data-sync-pill]').textContent, /Sin conexión/);

    // cambia el estado de la subtarea
    const sel = d.querySelector(`[data-status-for="${subUuid}"]`);
    sel.value = 'en_proceso';
    sel.dispatchEvent(new w.Event('change', { bubbles: true }));
    await until(async () => (await E.outbox()).length === 1, 'estado en la bandeja');

    // edita las notas de la subtarea (mientras, otra persona también las cambia en el servidor)
    chipFor(d, 'Crear presentación').click();
    await until(() => shown(d, '[data-panel="task"]'), 'editor sin conexión');
    f = fillTask(d, { notas: 'Usar la plantilla nueva. Llevar proyector' });
    submit(w, f);
    await until(async () => (await E.outbox()).filter((o) => o.uuid === subUuid).length === 1 && (await E.outbox())[0].type === 'task.update', 'estado y edición combinados en un solo cambio');

    // nueva subtarea con un adjunto, creada sin señal
    await until(() => shown(d, '[data-panel="task"]') && d.querySelector('[data-task-heading]').textContent.includes('tarea'), 'vuelve a la principal');
    d.querySelector('[data-action="add-subtask"]').click();
    await until(() => d.querySelector('[data-task-heading]').textContent === 'Nueva subtarea', 'nueva subtarea sin conexión');
    f = fillTask(d, { titulo: 'Imprimir material' });
    const pdf = new TextEncoder().encode('%PDF-1.4\nGuía impresa\n%%EOF');
    const file = new w.File([pdf], 'guia.pdf', { type: 'application/pdf' });
    if (!file.arrayBuffer) file.arrayBuffer = async () => pdf.buffer.slice(0);
    const input = d.querySelector('[data-attach-input]');
    Object.defineProperty(input, 'files', { value: [file], configurable: true });
    input.dispatchEvent(new w.Event('change', { bubbles: true }));
    await until(() => d.querySelectorAll('[data-attachments] li.pending').length === 1, 'adjunto en cola');
    submit(w, f);
    await until(async () => (await E.outbox()).some((o) => o.type === 'attachment.add'), 'subtarea y adjunto en la bandeja');
    assert.equal(S.tasks.size, 2, 'nada llegó al servidor todavía');
    await until(() => /guardada en el dispositivo/.test(toastText(d)), 'aviso de guardado local');

    // otra persona (con acceso) cambió las notas de la misma subtarea en el servidor
    const srv = await serverData(subUuid);
    const t = S.tasks.get(subUuid);
    t.ciphertext = await K.encryptTask(srv.key, subUuid, { ...srv.data, notas: 'Usar la plantilla nueva. Revisada por dirección' });
    t.revision += 1;

    /* ── 5. Vuelve la señal: se sube todo solo y se avisa ── */
    NET.down = false;
    nav.onLine = true;
    w.dispatchEvent(new w.Event('online'));
    await until(async () => (await E.outbox()).length === 0 && S.tasks.size === 3, 'bandeja vacía', 20000);
    await until(() => /Sincronizar calendario y tareas: Realizado/.test(toastText(d)), 'aviso Realizado');

    const sub = S.tasks.get(subUuid);
    assert.equal(sub.status, 'en_proceso');
    const merged = (await serverData(subUuid)).data;
    assert.match(merged.notas, /Revisada por dirección/, 'conserva el cambio de la otra persona');
    assert.match(merged.notas, /Notas sin conexión \(Ana Admin, .*\):\nUsar la plantilla nueva\. Llevar proyector/, 'y agrega el suyo, firmado');
    assert.ok(S.mails.some((m) => m.task === subUuid && m.to === 'en_proceso' && m.offline), 'aviso por correo del cambio hecho sin conexión');

    const printed = [...S.tasks.values()].find((x) => x.uuid !== subUuid && x.parent === parentUuid);
    assert.equal(printed.attachments.length, 1, 'adjunto subido');
    assert.ok(!new TextDecoder().decode(S.files.get(printed.attachments[0].uuid)).includes('Guía'), 'adjunto cifrado');
    assert.equal((await serverData(printed.uuid)).data.titulo, 'Imprimir material');

    // reintentar un lote ya aplicado no duplica nada
    const before = S.tasks.size;
    await E.sync();
    assert.equal(S.tasks.size, before);

    /* ── 6. Desvincular borra la copia local ── */
    d.querySelector('[data-sync-pill]').click();
    await until(() => shown(d, '[data-linked]'), 'panel vinculado');
    d.querySelector('[data-action="unlink"]').click();
    await until(async () => !(await E.device()) && S.devices.size === 0, 'desvinculado');
    assert.equal((await E.localTasks()).length, 0);
    d.querySelector('[data-action="lock"]').click();
});

test('motor: dispositivo revocado borra los datos locales', async () => {
    const E = await engine();
    await E.linkDevice({ token: 'revocado', user_id: 1 });
    await E.putTask({ uuid: 'x', attachments: [] });
    const r = await E.sync({ fetchImpl: async () => ({ ok: false, status: 401, json: async () => ({}) }) });
    assert.equal(r.status, 'revoked');
    assert.equal(await E.device(), undefined);
    assert.equal((await E.localTasks()).length, 0);
    assert.match(E.resultMessage(r).title, /Dispositivo desvinculado/);
    assert.match(E.resultMessage({ status: 'error', errors: 1, conflicts: 0, messages: [] }).title, /Con errores/);
});
