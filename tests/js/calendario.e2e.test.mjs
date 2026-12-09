// Prueba de extremo a extremo del calendario con jsdom, cifrado real y un backend falso en memoria.
// Ejecutar: node --test tests/js/
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { JSDOM, VirtualConsole } from 'jsdom';
import * as C from '../../resources/js/crypto/vault-crypto.js';
import * as K from '../../resources/js/crypto/calendar-crypto.js';
import * as D from '../../resources/js/data/calendar.js';

const ROOT = new URL('../../', import.meta.url);
const ITER = 100_000;
const CFG = (me, name) => ({
    keys_url: '/api/cuenta/llaves', recipients_url: '/api/boveda/destinatarios', auto_lock_minutes: 15, me, me_name: name,
    statuses: {}, adjuntos: { dias: 14, max_mb: 10, max_por_tarea: 5, extensiones: ['pdf', 'png', 'jpg', 'jpeg', 'webp', 'gif', 'docx', 'xlsx', 'csv', 'txt'] },
});

function blade(view, config) {
    const src = readFileSync(new URL(`resources/views/${view}.blade.php`, ROOT), 'utf8');
    const sec = (name) => src.match(new RegExp(`@section\\('${name}'\\)([\\s\\S]*?)@endsection`))?.[1] ?? '';
    const clean = (s) => s.replace(/\{\{--[\s\S]*?--\}\}/g, '').replace(/@json\(\$config\)/g, JSON.stringify(config)).replace(/\{\{[\s\S]*?\}\}/g, 'X');
    return `<!DOCTYPE html><html><head><meta name="csrf-token" content="csrf-test"></head><body>
        <header class="topbar"><a class="brand"><span>Empresa Demo</span></a>${clean(sec('topbar'))}</header>
        <main>${clean(sec('content'))}</main></body></html>`;
}

/* ───────── backend en memoria ───────── */
const ID = { ana: 1, beto: 2, carla: 3 };
const NAMES = { ana: 'Ana Admin', beto: 'Beto Usuario', carla: 'Carla Externa' };
const who = (id) => Object.keys(ID).find((k) => ID[k] === Number(id));
const S = { users: {}, current: 'ana', cals: new Map(), tasks: new Map(), files: new Map(), invitations: [], requests: [], exports: [], statusMails: [] };

async function account(name, pw, orgPublicKey) {
    const { payload, vaultKey } = await C.createAccount({ password: pw, salt: C.newSaltB64(), iterations: ITER, orgPublicKey, createOrganizationKey: !orgPublicKey });
    S.users[name] = { ...payload, vaultKey };
    return payload;
}

const calOf = (u) => [...S.cals.values()].find((c) => c.owner === u);
const permFor = (cal, u) => (cal.owner === u ? 'owner' : cal.access.get(u)?.permission ?? null);

function taskPayload(t, me) {
    const cal = S.cals.get(t.calendar);
    const perm = permFor(cal, me);
    const a = t.assignees.get(me);
    const edit = perm === 'owner' || perm === 'edit';
    return {
        uuid: t.uuid, calendar: cal.uuid, agenda_owner: NAMES[cal.owner], starts_at: t.starts_at, ends_at: t.ends_at, all_day: t.all_day,
        status: t.status, overdue: false, revision: t.revision, ciphertext: t.ciphertext,
        calendar_key: perm ? t.calendar_key : null, sealed_key: a ?? null,
        created_by: { id: ID[t.created_by], name: NAMES[t.created_by] },
        assignees: [...t.assignees.keys()].map((u) => ({ user_id: ID[u], name: NAMES[u] })),
        attachments: t.attachments, can: { edit, status: edit || !!a }, via: perm ? 'agenda' : 'responsable',
    };
}

const visible = (t, me) => permFor(S.cals.get(t.calendar), me) || t.assignees.has(me);

async function handle(method, url, b) {
    const me = S.current;
    const path = url.split('?')[0];
    if (path === '/api/cuenta/llaves') {
        const u = S.users[me];
        return [200, { kdf_salt: u.kdf_salt, kdf_iterations: u.kdf_iterations, protected_vault_key: u.protected_vault_key, protected_private_key: u.protected_private_key, public_key: u.public_key }];
    }
    if (path === '/api/boveda/destinatarios') {
        return [200, { recipients: Object.keys(S.users).filter((k) => k !== me).map((k) => ({ user_id: ID[k], name: NAMES[k], email: `${k}@empresa.cl`, public_key: S.users[k].public_key })) }];
    }
    if (path === '/api/calendario' && method === 'GET') {
        const own = calOf(me);
        return [200, {
            own: own ? { uuid: own.uuid, meta_ciphertext: own.meta, owner_key: own.owner_key, revision: own.revision,
                shares: [...own.access.entries()].map(([u, a]) => ({ user_id: ID[u], name: NAMES[u], email: `${u}@x.cl`, active: true, permission: a.permission })) } : null,
            shared: [...S.cals.values()].filter((c) => c.access.has(me)).map((c) => ({ uuid: c.uuid, meta_ciphertext: c.meta, revision: c.revision, sealed_key: c.access.get(me).sealed_key, permission: c.access.get(me).permission, owner_name: NAMES[c.owner] })),
            invitations: own ? S.invitations.filter((i) => i.cal === own.uuid && i.status !== 'completada').map((i) => ({ ...i, ready: i.status === 'aprobada' && !!S.users[i.user], public_key: S.users[i.user]?.public_key ?? null, user_id: ID[i.user] ?? null })) : [],
            digest: false,
        }];
    }
    if (path === '/api/calendario' && method === 'POST') {
        assert.ok(!calOf(me), 'una agenda por persona');
        S.cals.set(b.uuid, { uuid: b.uuid, owner: me, meta: b.meta_ciphertext, owner_key: b.owner_key, revision: 1, access: new Map() });
        return [201, { uuid: b.uuid, revision: 1 }];
    }
    if (path === '/api/calendario/exportado') {
        S.exports.push(b);
        return [200, { ok: true }];
    }
    if (path === '/api/calendario/preferencias') return [200, { digest: b.digest }];
    if (path === '/api/calendario/tareas' && method === 'GET') {
        return [200, { tasks: [...S.tasks.values()].filter((t) => visible(t, me)).map((t) => taskPayload(t, me)) }];
    }
    if (path === '/api/calendario/tareas' && method === 'POST') {
        const perm = permFor(S.cals.get(b.calendar), me);
        if (perm !== 'owner' && perm !== 'edit') return [403, { message: 'No puedes agregar tareas en esta agenda.' }];
        S.tasks.set(b.uuid, { uuid: b.uuid, calendar: b.calendar, created_by: me, starts_at: b.starts_at, ends_at: b.ends_at, all_day: b.all_day, status: b.status, ciphertext: b.ciphertext, calendar_key: b.calendar_key, revision: 1, assignees: new Map(Object.entries(b.assignees).map(([id, k]) => [who(id), k])), attachments: [] });
        return [201, { uuid: b.uuid, revision: 1 }];
    }
    let m = path.match(/^\/api\/calendario\/tareas\/([^/]+)(?:\/(estado|adjuntos))?$/);
    if (m) {
        const t = S.tasks.get(m[1]);
        if (!t || !visible(t, me)) return [404, { message: 'La tarea no existe.' }];
        const p = taskPayload(t, me);
        if (!m[2] && method === 'GET') return [200, { task: p }];
        if (m[2] === 'estado') {
            if (!p.can.status) return [403, { message: 'no' }];
            if (t.status !== b.status) S.statusMails.push({ by: me, from: t.status, to: b.status });
            Object.assign(t, { status: b.status, revision: t.revision + 1 });
            return [200, { status: t.status, revision: t.revision }];
        }
        if (m[2] === 'adjuntos') {
            if (!p.can.status) return [403, { message: 'no' }];
            const file = b.get('archivo');
            const bytes = new Uint8Array(await file.arrayBuffer());
            S.files.set(b.get('uuid'), bytes);
            const att = { uuid: b.get('uuid'), meta_ciphertext: b.get('meta_ciphertext'), size: bytes.length, expires_at: new Date(Date.now() + 14 * 864e5).toISOString(), uploaded_by: ID[me] };
            t.attachments.push(att);
            return [201, att];
        }
        if (!p.can.edit) return [403, { message: 'No puedes editar esta tarea.' }];
        if (method === 'PUT') {
            if (b.revision !== t.revision) return [409, { message: 'conflicto', conflict: true }];
            Object.assign(t, { starts_at: b.starts_at, ends_at: b.ends_at, all_day: b.all_day, status: b.status, ciphertext: b.ciphertext, calendar_key: b.calendar_key, revision: t.revision + 1,
                assignees: new Map(Object.entries(b.assignees).map(([id, k]) => [who(id), k])) });
            return [200, { revision: t.revision }];
        }
        if (method === 'DELETE') {
            S.tasks.delete(t.uuid);
            return [200, { ok: true }];
        }
    }
    m = path.match(/^\/api\/calendario\/adjuntos\/([^/]+)$/);
    if (m) {
        const t = [...S.tasks.values()].find((x) => x.attachments.some((a) => a.uuid === m[1]));
        if (!t || !visible(t, me)) return [404, {}];
        if (method === 'GET') return [200, S.files.get(m[1]), true];
        t.attachments = t.attachments.filter((a) => a.uuid !== m[1]);
        return [200, { ok: true }];
    }
    m = path.match(/^\/api\/calendario\/invitaciones\/(\d+)(?:\/(completar))?$/);
    if (m) {
        const inv = S.invitations.find((i) => i.id === Number(m[1]));
        const cal = S.cals.get(inv.cal);
        assert.equal(cal.owner, me);
        if (m[2]) {
            assert.equal(inv.status, 'aprobada');
            cal.access.set(inv.user, { sealed_key: b.sealed_key, permission: inv.permission });
            inv.status = 'completada';
        } else S.invitations = S.invitations.filter((i) => i !== inv);
        return [200, { ok: true }];
    }
    m = path.match(/^\/api\/calendario\/([^/]+)\/(compartir|revocar|invitar)$/);
    if (m) {
        const cal = S.cals.get(m[1]);
        if (cal.owner !== me) return [404, {}];
        if (m[2] === 'compartir') cal.access.set(who(b.user_id), { sealed_key: b.sealed_key, permission: b.permission });
        if (m[2] === 'revocar') cal.access.delete(who(b.user_id));
        if (m[2] === 'invitar') S.invitations.push({ id: S.invitations.length + 1, cal: cal.uuid, name: b.name, email: b.email, permission: b.permission, status: 'pendiente', user: null });
        return [200, { ok: true }];
    }
    m = path.match(/^\/api\/calendario\/([^/]+)$/);
    if (m && method === 'PUT') {
        const cal = S.cals.get(m[1]);
        if (b.revision !== cal.revision) return [409, { conflict: true, message: 'conflicto' }];
        Object.assign(cal, { meta: b.meta_ciphertext, revision: cal.revision + 1 });
        return [200, { revision: cal.revision }];
    }
    return null;
}

/* ───────── página ───────── */
let run = 0;
let previous = null;
const downloads = [];
async function openPage(as, view = 'list') {
    previous?.querySelector('[data-action="lock"]')?.click();
    S.current = as;
    const vc = new VirtualConsole();
    vc.on('jsdomError', (e) => { if (!/navigation/i.test(e.message)) console.error(e); });
    const dom = new JSDOM(blade('calendario/index', CFG(ID[as], NAMES[as])), { url: 'https://boveda.test/calendario', virtualConsole: vc });
    const w = dom.window;
    w.sessionStorage.setItem('bv.vault', C.toB64(await C.exportSymKey(S.users[as].vaultKey)));
    w.localStorage.setItem('bv.cal.prefs', JSON.stringify({ view }));
    w.HTMLAnchorElement.prototype.click = function () {};
    w.confirm = () => true;
    Object.assign(globalThis, { window: w, document: w.document, sessionStorage: w.sessionStorage, localStorage: w.localStorage, Option: w.Option, history: w.history });
    globalThis.URL.createObjectURL = (blob) => {
        downloads.push(blob);
        return 'blob:test';
    };
    globalThis.URL.revokeObjectURL = () => {};
    globalThis.fetch = async (url, opts = {}) => {
        const method = opts.method || 'GET';
        const isForm = opts.body instanceof FormData;
        const body = isForm ? opts.body : opts.body ? JSON.parse(opts.body) : undefined;
        assert.equal(opts.headers['X-CSRF-TOKEN'] ?? (method === 'GET' ? 'csrf-test' : undefined), 'csrf-test', 'falta CSRF');
        if (!isForm) S.requests.push(opts.body || '');
        const res = await handle(method, url, body);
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
const panelStatus = (d, name) => d.querySelector(`[data-panel="${name}"] .status`).textContent;
const fakeFile = (w, name, bytes, type) => {
    const f = new w.File([bytes], name, { type });
    // jsdom no implementa File.arrayBuffer en todas las versiones
    if (!f.arrayBuffer) f.arrayBuffer = async () => bytes.buffer.slice(0);
    return f;
};
const setFiles = (w, input, files) => {
    Object.defineProperty(input, 'files', { value: files, configurable: true });
    input.dispatchEvent(new w.Event('change', { bubbles: true }));
};

test('datos del calendario: rangos, filtros, firmas de archivos y exportación', () => {
    const wed = new Date(2026, 9, 21, 10, 0);
    assert.equal(D.ymd(D.startOfWeek(wed)), '2026-10-19', 'semana desde el lunes');
    const r = D.viewRange('month', wed);
    assert.equal(D.ymd(r.from), '2026-09-28');
    assert.equal((r.to - r.from) / 864e5, 42);
    assert.equal(D.viewTitle('month', wed), 'Octubre 2026');
    const t = { start: new Date(2026, 9, 1, 9), end: null, all_day: false, status: 'pendiente', data: { titulo: 'Informe', prioridad: 'urgente', etiqueta: { id: 'importante' } }, assignees: [{ user_id: 2, name: 'Beto' }], created_by: { id: 1 }, calendar: 'c1' };
    const now = new Date(2026, 9, 2);
    assert.ok(D.isOverdue(t, now));
    assert.ok(D.matches(t, { quick: new Set(['urgentes', 'atrasadas']) }, 1, now));
    assert.ok(!D.matches(t, { quick: new Set(['asignadas']) }, 1, now), 'no está asignada a Ana');
    assert.ok(D.matches(t, { quick: new Set(['asignadas']) }, 2, now));
    assert.ok(!D.matches(t, { quick: new Set(['finalizadas']) }, 1, now));
    assert.ok(D.matches(t, { text: 'beto' }, 1, now));
    assert.ok(!D.matches({ ...t, status: 'finalizada' }, { hideClosed: true }, 1, now));
    const pdf = new TextEncoder().encode('%PDF-1.7 ...');
    assert.ok(D.sniffOk('pdf', pdf));
    assert.ok(!D.sniffOk('pdf', new Uint8Array([0x4d, 0x5a, 0, 0])), 'ejecutable renombrado');
    assert.ok(!D.sniffOk('txt', new TextEncoder().encode('#!/bin/sh\nrm -rf /')), 'script renombrado');
    assert.ok(!D.sniffOk('svg', new TextEncoder().encode('<svg/>')));
    assert.match(D.checkFile({ name: 'virus.exe', size: 10 }, { extensiones: ['pdf'], max_mb: 10 }), /no permitido/);
    assert.match(D.checkFile({ name: 'a.pdf', size: 11 * 1048576 }, { extensiones: ['pdf'], max_mb: 10 }), /10 MB/);
    assert.deepEqual(D.exportRow(t, now).slice(0, 9), ['01-10-2026', '09:00', '', 'Informe', '', 'Pendiente', 'Urgente', '', 'Beto']);
});

test('calendario: tarea cifrada con responsable, adjunto, estado, compartir e invitación externa', async () => {
    const ana = await account('ana', 'Frase-Maestra-De-Ana-2026', null);
    await account('beto', 'Frase-Maestra-De-Beto-2026', ana.organization.public_key);

    /* Ana: la agenda se crea sola con las etiquetas sugeridas */
    let { w, d } = await openPage('ana');
    await until(() => shown(d, '[data-state="unlocked"]') && calOf('ana'), 'agenda creada');
    const anaCal = calOf('ana');
    const meta = await K.decryptCalendarMeta(await K.openOwnCalendarKey(S.users.ana.vaultKey, anaCal.uuid, anaCal.owner_key), anaCal.uuid, anaCal.meta);
    assert.equal(meta.nombre, 'Agenda de Ana Admin');
    assert.equal(meta.etiquetas[0].color, 'rojo');
    assert.ok(!anaCal.meta.includes('Agenda'), 'el nombre viaja cifrado');

    /* nueva tarea urgente, etiqueta Importante, responsable Beto, con adjunto PDF */
    d.querySelector('[data-action="new-task"]').click();
    await until(() => shown(d, '[data-panel="task"]'), 'editor');
    const f = d.querySelector('[data-task-form]');
    submit(w, f);
    await until(() => /título/.test(panelStatus(d, 'task')), 'título obligatorio');
    f.elements.namedItem('titulo').value = 'Preparar informe trimestral';
    f.elements.namedItem('prioridad').value = 'urgente';
    f.elements.namedItem('etiqueta').value = 'importante';
    f.elements.namedItem('notas').value = 'Revisar cifras con finanzas';
    const today = new Date();
    f.elements.namedItem('fecha').value = D.ymd(today);
    f.elements.namedItem('hora').value = '23:30';
    const beto = d.querySelector(`[data-assignee="${ID.beto}"]`);
    beto.checked = true;

    const input = d.querySelector('[data-attach-input]');
    setFiles(w, input, [fakeFile(w, 'malo.exe', new Uint8Array([0x4d, 0x5a]), 'application/x-msdownload')]);
    await until(() => /no permitido/.test(panelStatus(d, 'task')), 'tipo bloqueado');
    setFiles(w, input, [fakeFile(w, 'falso.pdf', new Uint8Array([0x4d, 0x5a, 1, 2]), 'application/pdf')]);
    await until(() => /no corresponde/.test(panelStatus(d, 'task')), 'firma inválida');
    const pdfBytes = new TextEncoder().encode('%PDF-1.4\nInforme confidencial de prueba\n%%EOF');
    setFiles(w, input, [fakeFile(w, 'informe.pdf', pdfBytes, 'application/pdf')]);
    await until(() => d.querySelectorAll('[data-attachments] li.pending').length === 1, 'adjunto en cola');

    submit(w, f);
    await until(() => S.tasks.size === 1 && chips(d).length === 1, 'tarea creada');
    const [task] = S.tasks.values();
    assert.equal(task.attachments.length, 1, 'adjunto subido');
    assert.ok(task.assignees.has('beto'));
    const stored = S.files.get(task.attachments[0].uuid);
    assert.ok(!new TextDecoder().decode(stored).includes('confidencial'), 'el archivo se guarda cifrado');
    assert.equal(chips(d)[0].dataset.color, 'rojo');
    assert.ok(chips(d)[0].classList.contains('urgent'));

    /* filtros */
    const chipFilter = (k) => d.querySelector(`[data-quick="${k}"]`);
    chipFilter('finalizadas').click();
    await until(() => chips(d).length === 0, 'filtro finalizadas');
    chipFilter('finalizadas').click();
    chipFilter('urgentes').click();
    await until(() => chips(d).length === 1, 'filtro urgentes');
    chipFilter('asignadas').click();
    await until(() => chips(d).length === 0, 'Ana no es responsable');
    d.querySelector('[data-action="clear-filters"]').click();
    await until(() => chips(d).length === 1, 'sin filtros');

    /* exportar CSV */
    d.querySelector('[data-action="export"]').click();
    downloads.length = 0;
    submit(w, d.querySelector('[data-export-form]'));
    await until(() => S.exports.length === 1, 'exportado');
    const csv = await downloads[0].text();
    assert.match(csv, /Preparar informe trimestral/);
    assert.match(csv, /Urgente/);
    assert.match(csv, /Beto Usuario/);

    /* nada en claro al servidor */
    const sent = S.requests.join('\n');
    for (const secret of ['Preparar informe', 'finanzas', 'Importante', 'Agenda de Ana']) assert.ok(!sent.includes(secret), `servidor vio: ${secret}`);

    /* Beto: sin acceso a la agenda de Ana, ve la tarea por ser responsable */
    ({ w, d } = await openPage('beto'));
    await until(() => chips(d).length === 1, 'Beto ve la tarea');
    assert.match(chips(d)[0].textContent, /Preparar informe trimestral/);
    assert.match(chips(d)[0].textContent, /agenda de Ana Admin/);
    assert.equal(chips(d)[0].dataset.color, 'rojo', 'usa la copia de la etiqueta');
    const sel = d.querySelector('[data-status-for]');
    sel.value = 'en_proceso';
    sel.dispatchEvent(new w.Event('change', { bubbles: true }));
    await until(() => task.status === 'en_proceso', 'estado cambiado por el responsable');
    assert.deepEqual(S.statusMails.at(-1), { by: 'beto', from: 'pendiente', to: 'en_proceso' });

    /* Beto abre la tarea: solo lectura, salvo estado y adjuntos; descarga y descifra el PDF */
    chips(d)[0].click();
    await until(() => shown(d, '[data-panel="task"]') && d.querySelector('[data-download]'), 'detalle');
    const bf = d.querySelector('[data-task-form]');
    assert.ok(bf.elements.namedItem('titulo').disabled, 'Beto no edita el contenido');
    assert.ok(!bf.elements.namedItem('status').disabled);
    assert.equal(d.querySelector('[data-action="delete-task"]').hidden, true);
    downloads.length = 0;
    d.querySelector('[data-download]').click();
    await until(() => downloads.length === 1, 'descarga');
    assert.deepEqual(new Uint8Array(await downloads[0].arrayBuffer()), pdfBytes);
    d.querySelector('[data-panel="task"] [data-action="close"]').click();

    /* Ana comparte su agenda con Beto (solo ver) e invita a Carla (externa) */
    ({ w, d } = await openPage('ana'));
    await until(() => chips(d).length === 1, 'Ana de vuelta');
    d.querySelector('[data-action="share"]').click();
    await until(() => shown(d, '[data-panel="share"]'), 'panel compartir');
    const sf = d.querySelector('[data-share-form]');
    sf.elements.namedItem('user_id').value = String(ID.beto);
    submit(w, sf);
    await until(() => anaCal.access.get('beto')?.permission === 'view', 'compartida');
    const inv = d.querySelector('[data-invite-form]');
    inv.elements.namedItem('name').value = NAMES.carla;
    inv.elements.namedItem('email').value = 'carla@externa.cl';
    submit(w, inv);
    await until(() => S.invitations.length === 1 && /esperando aprobación/.test(d.querySelector('[data-invitations]').textContent), 'invitación pendiente');

    /* el administrador aprueba y Carla activa su cuenta → al abrir, Ana completa el acceso */
    S.invitations[0].status = 'aprobada';
    S.invitations[0].user = 'carla';
    await account('carla', 'Frase-Maestra-De-Carla-2026', ana.organization.public_key);
    ({ w, d } = await openPage('ana'));
    await until(() => anaCal.access.has('carla') && S.invitations[0].status === 'completada', 'acceso completado');
    const carlaKey = await K.openSharedCalendarKey(await C.openPrivateKey(S.users.carla.vaultKey, S.users.carla.protected_private_key, 'private-key'), anaCal.access.get('carla').sealed_key);
    assert.equal((await K.decryptCalendarMeta(carlaKey, anaCal.uuid, anaCal.meta)).nombre, 'Agenda de Ana Admin');

    /* Beto (solo ver) ya ve la agenda de Ana en el filtro, pero no puede crear tareas en ella */
    ({ w, d } = await openPage('beto'));
    await until(() => [...d.querySelectorAll('[data-f="calendar"] option')].some((o) => /Ana Admin/.test(o.textContent)), 'agenda compartida visible');
    d.querySelector('[data-action="new-task"]').click();
    await until(() => shown(d, '[data-panel="task"]'), 'editor de Beto');
    const opts = [...d.querySelector('[data-task-form] select[name="calendar"]').options].map((o) => o.value);
    assert.ok(!opts.includes(anaCal.uuid), 'solo agendas donde puede editar');
    d.querySelector('[data-panel="task"] [data-action="close"]').click();
    d.querySelector('[data-action="lock"]').click();
});
