import * as C from '../crypto/vault-crypto.js';
import * as K from '../crypto/calendar-crypto.js';
import { api } from '../lib/http.js';
import { clearVaultKey, loadVaultKey, startAutoLock, storeVaultKey } from '../lib/session-keys.js';
import { busy, companyName, readConfig, status } from '../lib/ui.js';
import * as D from '../data/calendar.js';
import { toDelimited } from '../data/csv.js';
import { buildPdf } from '../data/pdf.js';

/*
 * Calendario. Título, notas, prioridad, etiquetas y adjuntos se cifran en este navegador;
 * el servidor conoce fechas, estado y responsables (para avisos por correo).
 * Todo dato descifrado se inserta con textContent (nunca innerHTML).
 */

const root = document.getElementById('calendario');
const cfg = readConfig(root);
const $ = (sel, el = root) => el.querySelector(sel);
const $$ = (sel, el = root) => [...el.querySelectorAll(sel)];
const field = (form, name) => form.elements.namedItem(name);
const el = (tag, props = {}, ...children) => {
    const n = Object.assign(document.createElement(tag), props);
    for (const c of children) if (c !== null && c !== undefined && c !== false) n.append(c);
    return n;
};
const svgIcon = (href) => {
    const ns = 'http://www.w3.org/2000/svg';
    const svg = document.createElementNS(ns, 'svg');
    svg.setAttribute('class', 'i');
    const use = document.createElementNS(ns, 'use');
    use.setAttribute('href', href);
    svg.append(use);
    return svg;
};

const API = '/api/calendario';
const S = {
    ready: false, vaultKey: null, privateKey: null, keys: null,
    own: null,            // { uuid, key, meta, revision, shares }
    calendars: new Map(), // uuid → { uuid, key, meta, permission, owner_name }
    invitations: [], digest: false, recipients: null,
    tasks: new Map(),     // uuid → tarea descifrada
    view: 'month', anchor: new Date(),
    filters: { quick: new Set(), status: '', label: '', assignee: '', calendar: '', text: '', hideClosed: false },
    editing: null, pendingFiles: [], newParent: null, subtasks: [],
    // sin conexión
    engine: null,         // módulo sync-engine (IndexedDB), o false si el navegador no lo permite
    linked: null,         // dispositivo vinculado { token, name, expires_at, user_id }
    local: false,         // true: se trabaja con la copia del dispositivo (sin señal)
    bootOnline: false,    // la página se cargó fresca desde el servidor (sesión válida)
    snap: null,
};
const ENGINE_URL = cfg.engine_url || '/offline/sync-engine.js';
const SYNC_TAG = 'boveda-cal-sync';
const PREFS = 'bv.cal.prefs';
const lockedForm = $('[data-state="locked"]');
const unlockedView = $('[data-state="unlocked"]');
const lockBtn = document.querySelector('[data-action="lock"]');
const panels = $$('.overlay');
let stopAutoLock = () => {};
let toastTimer;
let returnFocus = null;
let loadSeq = 0;

/* ───────── utilidades ───────── */

function toast(message) {
    const t = $('[data-toast]');
    t.textContent = message;
    t.hidden = false;
    clearTimeout(toastTimer);
    toastTimer = setTimeout(() => (t.hidden = true), 4500);
}

function openPanel(name) {
    returnFocus = document.activeElement;
    panels.forEach((p) => (p.hidden = p.dataset.panel !== name));
    const p = $(`[data-panel="${name}"]`);
    status(p, '');
    p.querySelector('input:not([type=hidden]):not([type=checkbox]):not([type=radio]):not([type=file]), select, textarea')?.focus();
    return p;
}

function closePanels() {
    panels.forEach((p) => (p.hidden = true));
    S.editing = null;
    S.newParent = null;
    S.pendingFiles = [];
    $('[data-attachments]').replaceChildren();
    if (returnFocus?.isConnected) returnFocus.focus();
    returnFocus = null;
}

function download(bytesOrText, filename, type) {
    const blob = new Blob([bytesOrText], { type });
    const a = el('a', { href: URL.createObjectURL(blob), download: filename });
    document.body.append(a);
    a.click();
    a.remove();
    setTimeout(() => URL.revokeObjectURL(a.href), 2000);
}

function savePrefs() {
    try {
        localStorage.setItem(PREFS, JSON.stringify({ view: S.view, hideClosed: S.filters.hideClosed }));
    } catch {
        /* preferencia local, opcional */
    }
}

function loadPrefs() {
    let saved = null;
    try {
        saved = JSON.parse(localStorage.getItem(PREFS) || 'null');
    } catch {
        /* sin preferencias */
    }
    if (saved) {
        if (['month', 'week', 'day', 'list'].includes(saved.view)) S.view = saved.view;
        S.filters.hideClosed = !!saved.hideClosed;
    } else if (window.matchMedia?.('(max-width: 640px)')?.matches) {
        S.view = 'list'; // en el celular la lista se lee mejor que la grilla del mes
    }
}

/** Subida multipart con CSRF (el archivo ya va cifrado). */
async function upload(url, form) {
    const csrf = document.querySelector('meta[name="csrf-token"]')?.content;
    const res = await fetch(url, { method: 'POST', credentials: 'same-origin', headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest', ...(csrf ? { 'X-CSRF-TOKEN': csrf } : {}) }, body: form });
    let data = {};
    try {
        data = await res.json();
    } catch {
        /* sin JSON */
    }
    if (!res.ok) throw new Error((data.errors && Object.values(data.errors)[0]?.[0]) || data.message || (res.status === 413 ? 'El archivo es demasiado grande para el servidor.' : `Error al subir (${res.status}).`));
    return data;
}

/* ───────── agendas ───────── */

async function loadState() {
    if (S.local) return loadStateLocal();
    const st = await api(API, { method: 'GET' });
    S.calendars.clear();
    S.digest = st.digest;
    S.invitations = st.invitations;

    if (!st.own) {
        const uuid = crypto.randomUUID();
        const meta = { nombre: `Agenda de ${cfg.me_name}`, etiquetas: D.DEFAULT_LABELS };
        const { calKey, payload } = await K.createCalendar(S.vaultKey, uuid, meta);
        await api(API, { body: payload });
        S.own = { uuid, key: calKey, meta, revision: 1, shares: [] };
    } else {
        const key = await K.openOwnCalendarKey(S.vaultKey, st.own.uuid, st.own.owner_key);
        S.own = { uuid: st.own.uuid, key, meta: await K.decryptCalendarMeta(key, st.own.uuid, st.own.meta_ciphertext), revision: st.own.revision, shares: st.own.shares };
    }
    S.calendars.set(S.own.uuid, { ...S.own, permission: 'owner', owner_name: cfg.me_name });

    for (const c of st.shared) {
        try {
            const key = await K.openSharedCalendarKey(S.privateKey, c.sealed_key);
            S.calendars.set(c.uuid, { uuid: c.uuid, key, meta: await K.decryptCalendarMeta(key, c.uuid, c.meta_ciphertext), permission: c.permission, owner_name: c.owner_name });
        } catch {
            /* agenda que no se pudo abrir: se omite */
        }
    }
    await completeInvitations();
    renderFilterOptions();
}

/** Sin señal: agendas y personas desde la última instantánea descargada (todo cifrado). */
async function loadStateLocal() {
    const snap = (S.snap = await S.engine.snapshot());
    if (!snap?.own) throw new Error('Este dispositivo aún no tiene tus tareas. Conéctate una vez y sincroniza.');
    S.calendars.clear();
    S.invitations = [];
    const key = await K.openOwnCalendarKey(S.vaultKey, snap.own.uuid, snap.own.owner_key);
    S.own = { uuid: snap.own.uuid, key, meta: await K.decryptCalendarMeta(key, snap.own.uuid, snap.own.meta_ciphertext), revision: snap.own.revision, shares: [] };
    S.calendars.set(S.own.uuid, { ...S.own, permission: 'owner', owner_name: cfg.me_name });
    for (const c of snap.shared ?? []) {
        try {
            const k = await K.openSharedCalendarKey(S.privateKey, c.sealed_key);
            S.calendars.set(c.uuid, { uuid: c.uuid, key: k, meta: await K.decryptCalendarMeta(k, c.uuid, c.meta_ciphertext), permission: c.permission, owner_name: c.owner_name });
        } catch {
            /* agenda que no se pudo abrir */
        }
    }
    S.recipients = snap.recipients ?? [];
    renderFilterOptions();
}

/** Invitaciones aprobadas cuya cuenta ya se activó: se sella la llave de la agenda para esa persona. */
async function completeInvitations() {
    for (const inv of S.invitations.filter((i) => i.ready && i.public_key)) {
        try {
            const sealed_key = await K.sealKey(S.own.key, inv.public_key);
            await api(`${API}/invitaciones/${inv.id}/completar`, { body: { sealed_key } });
            inv.status = 'completada';
            toast(`${inv.name} activó su cuenta: ya puede ver tu agenda.`);
        } catch {
            /* se reintenta la próxima vez */
        }
    }
    S.invitations = S.invitations.filter((i) => i.status !== 'completada');
}

const labelsOf = (calUuid) => S.calendars.get(calUuid)?.meta?.etiquetas ?? [];
const editableCalendars = () => [...S.calendars.values()].filter((c) => c.permission === 'owner' || c.permission === 'edit');

/** Etiqueta vigente: la de la agenda (si la persona tiene acceso) o la copia guardada en la tarea. */
function labelOf(t) {
    const id = t.data?.etiqueta?.id;
    if (!id) return null;
    return labelsOf(t.calendar).find((l) => l.id === id) ?? t.data.etiqueta;
}

/* ───────── tareas ───────── */

async function decryptTask(raw) {
    const cal = S.calendars.get(raw.calendar);
    const t = {
        ...raw,
        start: new Date(raw.starts_at),
        end: raw.ends_at ? new Date(raw.ends_at) : null,
        data: null, key: null, error: false,
    };
    try {
        t.key = await K.openTaskKey({ calKey: cal?.key, calUuid: raw.calendar, taskUuid: raw.uuid, calendarKey: raw.calendar_key, sealedKey: raw.sealed_key, privateKey: S.privateKey });
        t.data = await K.decryptTask(t.key, raw.uuid, raw.ciphertext);
    } catch {
        t.error = true;
        t.data = { titulo: 'No se pudo descifrar esta tarea' };
    }
    return t;
}

async function loadTasks() {
    const seq = ++loadSeq;
    let raws;
    if (S.local) {
        raws = await S.engine.localTasks();
    } else {
        const { from, to } = D.viewRange(S.view, S.anchor);
        // en Mes/Lista se carga además la semana siguiente para "Vencen esta semana"
        try {
            raws = (await api(`${API}/tareas?desde=${encodeURIComponent(from.toISOString())}&hasta=${encodeURIComponent(D.addDays(to, 7).toISOString())}`, { method: 'GET' })).tasks;
        } catch (err) {
            if (!(await fallBackToLocal(err))) throw err;
            raws = await S.engine.localTasks();
        }
    }
    const tasks = await Promise.all(raws.map(decryptTask));
    if (seq !== loadSeq) return; // llegó una carga más nueva
    S.tasks = new Map(tasks.map((t) => [t.uuid, t]));
    for (const t of tasks) if (t.parent) t.parentTitle = S.tasks.get(t.parent)?.data?.titulo ?? t.data?.principal?.titulo ?? '';
    render();
}

const parentTitleOf = (t) => (t.parent ? S.tasks.get(t.parent)?.data?.titulo ?? t.parentTitle ?? t.data?.principal?.titulo ?? '' : '');

function visibleTasks() {
    const me = cfg.me;
    return [...S.tasks.values()].filter((t) => D.matches(t, S.filters, me)).sort(D.sortTasks);
}

function inRange(t, from, to) {
    const end = t.end ?? t.start;
    return t.start < to && end >= from;
}

/* ───────── render ───────── */

function render() {
    $('[data-cal-title]').textContent = D.viewTitle(S.view, S.anchor);
    $$('[data-view-btn]').forEach((b) => b.setAttribute('aria-selected', String(b.dataset.viewBtn === S.view)));
    renderQuick();
    renderLegend();
    const list = visibleTasks();
    const { from, to } = D.viewRange(S.view, S.anchor);
    const shown = list.filter((t) => inRange(t, from, to));
    const overdueOutside = list.filter((t) => !inRange(t, from, to) && D.isOverdue(t));
    const win = S.local && S.snap?.window ? `Sin conexión: tienes las tareas del ${D.shortDate(new Date(S.snap.window.desde))} al ${D.shortDate(D.addDays(new Date(S.snap.window.hasta), -1))} · ` : '';
    $('[data-cal-count]').textContent = `${win}${shown.length} tarea(s) en este periodo${overdueOutside.length ? ` · ${overdueOutside.length} atrasada(s) de antes` : ''}`;
    const view = $('[data-cal-view]');
    view.dataset.mode = S.view;
    if (S.view === 'month') view.replaceChildren(renderMonth(shown));
    else if (S.view === 'list') view.replaceChildren(renderList(shown, overdueOutside));
    else view.replaceChildren(renderColumns(shown, S.view === 'day' ? 1 : 7));
    $('[data-action="clear-filters"]').hidden = !filtersActive();
    $('[data-action="new-task"]').hidden = editableCalendars().length === 0;
    updatePill();
}

function chip(t, { long = false } = {}) {
    const b = el('button', { type: 'button', className: 'task-chip' });
    b.dataset.task = t.uuid;
    b.dataset.status = t.status;
    const label = labelOf(t);
    if (label && D.isColor(label.color)) b.dataset.color = label.color;
    if (D.isOverdue(t)) b.classList.add('overdue');
    if (t.data?.prioridad === 'urgente') b.classList.add('urgent');
    const dot = el('span', { className: 'st-dot' });
    dot.setAttribute('aria-hidden', 'true');
    const time = el('span', { className: 'chip-time', textContent: t.all_day ? '' : D.hm(t.start) });
    const title = el('span', { className: 'chip-title', textContent: `${t.parent ? '↳ ' : ''}${t.data?.titulo || '(sin título)'}` });
    if (t.parent) b.classList.add('is-sub');
    if (t._local || t.attachments?.some((a) => a.pending)) b.classList.add('unsynced');
    b.append(dot, time, title);
    if (long) {
        const meta = [D.timeText(t), D.statusLabel(t.status)];
        if (t.parent) meta.push(`Parte de: ${parentTitleOf(t)}`);
        if (t.subtasks?.total) meta.push(`${t.subtasks.total - t.subtasks.open}/${t.subtasks.total} subtareas`);
        if (t.assignees.length) meta.push(t.assignees.map((a) => a.name).join(', '));
        if (t.via === 'responsable') meta.push(`agenda de ${t.agenda_owner}`);
        if (label) meta.push(label.nombre);
        b.replaceChildren(dot, el('span', { className: 'chip-body' }, title, el('span', { className: 'chip-meta', textContent: meta.join(' · ') })));
        if (t.data?.notas) b.querySelector('.chip-body').append(el('span', { className: 'chip-notes', textContent: t.data.notas }));
    }
    b.title = `${t.data?.titulo || ''} — ${D.statusLabel(t.status)}${D.isOverdue(t) ? ' (atrasada)' : ''}`;
    if (t.attachments?.length) b.append(svgIcon('#i-clip'));
    return b;
}

const byDay = (tasks) => {
    const map = new Map();
    for (const t of tasks) {
        const k = D.ymd(t.start);
        if (!map.has(k)) map.set(k, []);
        map.get(k).push(t);
    }
    return map;
};

function renderMonth(tasks) {
    const { from } = D.viewRange('month', S.anchor);
    const days = byDay(tasks);
    const today = D.ymd(new Date());
    const grid = el('div', { className: 'month-grid' });
    grid.setAttribute('role', 'grid');
    grid.append(...D.WEEKDAYS.map((w) => el('div', { className: 'wd', textContent: w })));
    for (let i = 0; i < 42; i++) {
        const d = D.addDays(from, i);
        const key = D.ymd(d);
        const cell = el('div', { className: 'day-cell' });
        cell.dataset.day = key;
        if (d.getMonth() !== S.anchor.getMonth()) cell.classList.add('other');
        if (key === today) cell.classList.add('today');
        const num = el('button', { type: 'button', className: 'day-num', textContent: String(d.getDate()) });
        num.dataset.goto = key;
        num.setAttribute('aria-label', `Ver ${D.dayHeading(d)}`);
        cell.append(num);
        const list = days.get(key) ?? [];
        list.slice(0, 3).forEach((t) => cell.append(chip(t)));
        if (list.length > 3) {
            const more = el('button', { type: 'button', className: 'more-chip', textContent: `+${list.length - 3} más` });
            more.dataset.goto = key;
            cell.append(more);
        }
        grid.append(cell);
    }
    return grid;
}

function renderColumns(tasks, n) {
    const start = n === 1 ? D.startOfDay(S.anchor) : D.startOfWeek(S.anchor);
    const days = byDay(tasks);
    const today = D.ymd(new Date());
    const wrap = el('div', { className: `cols cols-${n}` });
    for (let i = 0; i < n; i++) {
        const d = D.addDays(start, i);
        const key = D.ymd(d);
        const col = el('section', { className: 'day-col' });
        col.dataset.day = key;
        if (key === today) col.classList.add('today');
        const head = el('button', { type: 'button', className: 'col-head', textContent: n === 1 ? D.dayHeading(d) : `${D.WEEKDAYS[i]} ${d.getDate()}` });
        head.dataset.goto = key;
        col.append(head);
        const list = days.get(key) ?? [];
        list.forEach((t) => col.append(chip(t, { long: n === 1 })));
        if (!list.length) col.append(el('p', { className: 'muted small col-empty', textContent: 'Sin tareas' }));
        wrap.append(col);
    }
    return wrap;
}

function statusSelect(t) {
    const s = el('select', { className: 'inline-status' });
    s.setAttribute('aria-label', 'Cambiar estado');
    s.dataset.statusFor = t.uuid;
    s.append(...D.STATUSES.map((x) => new Option(x.label, x.key, false, x.key === t.status)));
    return s;
}

function renderList(tasks, overdueOutside) {
    const wrap = el('div', { className: 'task-list' });
    const group = (title, list, cls = '') => {
        const sec = el('section', { className: `list-day ${cls}` }, el('h3', { textContent: title }));
        const ul = el('ul');
        for (const t of list) {
            const li = el('li', { className: 'list-item' });
            li.append(chip(t, { long: true }));
            if (t.can.status && !t.error) li.append(statusSelect(t));
            ul.append(li);
        }
        sec.append(ul);
        wrap.append(sec);
    };
    if (overdueOutside.length) group(`Atrasadas de periodos anteriores (${overdueOutside.length})`, overdueOutside, 'overdue-group');
    for (const [k, list] of byDay(tasks)) group(D.dayHeading(D.parseYmd(k)), list);
    if (!tasks.length && !overdueOutside.length) {
        wrap.append(el('div', { className: 'card empty' }, svgIcon('#i-calendar'), el('h2', { textContent: filtersActive() ? 'Ninguna tarea coincide con los filtros' : 'No hay tareas en este periodo' }),
            el('p', { className: 'muted', textContent: filtersActive() ? 'Prueba quitando algún filtro.' : 'Crea una con "Nueva tarea".' })));
    }
    return wrap;
}

function renderLegend() {
    const items = D.STATUSES.map((s) => {
        const sp = el('span', { className: 'legend-item' });
        sp.dataset.status = s.key;
        sp.append(el('span', { className: 'st-dot' }), document.createTextNode(s.label));
        return sp;
    });
    const od = el('span', { className: 'legend-item overdue-mark', textContent: 'Atrasada' });
    const labels = [...new Map([...S.calendars.values()].flatMap((c) => c.meta?.etiquetas ?? []).map((l) => [l.id + l.color, l])).values()].map((l) => {
        const sp = el('span', { className: 'legend-tag', textContent: l.nombre });
        sp.dataset.color = l.color;
        return sp;
    });
    $('[data-legend]').replaceChildren(...items, od, ...labels);
}

/* ───────── filtros ───────── */

function filtersActive() {
    const f = S.filters;
    return f.quick.size > 0 || f.status || f.label || f.assignee || f.calendar || f.text;
}

function renderQuick() {
    $('[data-quick]').replaceChildren(...D.QUICK_FILTERS.map((q) => {
        const b = el('button', { type: 'button', className: 'chip-filter', textContent: q.label });
        b.dataset.quick = q.key;
        b.setAttribute('aria-pressed', String(S.filters.quick.has(q.key)));
        return b;
    }));
}

function renderFilterOptions() {
    const F = $('[data-filters]');
    const keep = (sel, opts) => {
        const v = sel.value;
        sel.replaceChildren(...opts);
        sel.value = [...sel.options].some((o) => o.value === v) ? v : '';
    };
    keep($('[data-f="status"]', F), [new Option('Todos los estados', ''), ...D.STATUSES.map((s) => new Option(s.label, s.key))]);
    const labels = new Map([...S.calendars.values()].flatMap((c) => (c.meta?.etiquetas ?? []).map((l) => [l.id, l.nombre])));
    keep($('[data-f="label"]', F), [new Option('Todas las etiquetas', ''), ...[...labels].map(([id, n]) => new Option(n, id))]);
    const people = new Map([[cfg.me, 'Yo'], ...(S.recipients ?? []).map((r) => [r.user_id, r.name])]);
    keep($('[data-f="assignee"]', F), [new Option('Todos los responsables', ''), ...[...people].map(([id, n]) => new Option(n, String(id)))]);
    keep($('[data-f="calendar"]', F), [new Option('Todas las agendas', ''), ...[...S.calendars.values()].map((c) => new Option(c.permission === 'owner' ? `${c.meta.nombre} (mía)` : `${c.meta.nombre} · ${c.owner_name}`, c.uuid))]);
    $('[data-f="hideClosed"]', F).checked = S.filters.hideClosed;
}

$('[data-filters]').addEventListener('click', (e) => {
    const q = e.target.closest('[data-quick]')?.dataset.quick;
    if (!q || !e.target.matches('button')) return;
    if (S.filters.quick.has(q)) S.filters.quick.delete(q);
    else S.filters.quick.add(q);
    render();
});
$('[data-filters]').addEventListener('input', (e) => {
    const k = e.target.dataset.f;
    if (!k) return;
    S.filters[k] = e.target.type === 'checkbox' ? e.target.checked : e.target.value.trim();
    if (k === 'hideClosed') savePrefs();
    render();
});
$('[data-action="toggle-filters"]').addEventListener('click', (e) => {
    const open = $('[data-filters]').classList.toggle('open');
    e.currentTarget.setAttribute('aria-expanded', String(open));
});
$('[data-action="clear-filters"]').addEventListener('click', () => {
    Object.assign(S.filters, { quick: new Set(), status: '', label: '', assignee: '', calendar: '', text: '' });
    $$('[data-filters] select').forEach((s) => (s.value = ''));
    $('[data-f="text"]').value = '';
    render();
});

/* ───────── navegación ───────── */

async function go(view = S.view, anchor = S.anchor) {
    S.view = view;
    S.anchor = anchor;
    savePrefs();
    render();
    await loadTasks();
}

$('[data-action="today"]').addEventListener('click', () => go(S.view, new Date()));
$('[data-action="prev"]').addEventListener('click', () => go(S.view, D.shiftAnchor(S.view, S.anchor, -1)));
$('[data-action="next"]').addEventListener('click', () => go(S.view, D.shiftAnchor(S.view, S.anchor, 1)));
$$('[data-view-btn]').forEach((b) => b.addEventListener('click', () => go(b.dataset.viewBtn)));

$('[data-cal-view]').addEventListener('click', (e) => {
    const goto = e.target.closest('[data-goto]');
    if (goto) return go('day', D.parseYmd(goto.dataset.goto));
    const c = e.target.closest('[data-task]');
    if (c) return openTask(S.tasks.get(c.dataset.task));
    const cell = e.target.closest('.day-cell, .day-col');
    if (cell && editableCalendars().length && e.target === cell) openTask(null, D.parseYmd(cell.dataset.day));
});
$('[data-cal-view]').addEventListener('change', async (e) => {
    const uuid = e.target.dataset.statusFor;
    if (!uuid) return;
    await changeStatus(S.tasks.get(uuid), e.target.value);
});

/** Aviso al finalizar una tarea principal con subtareas abiertas (se permite igual). */
async function confirmCloseParent(t, statusKey) {
    if (statusKey !== 'finalizada' || t.parent) return true;
    let open = t.subtasks?.open ?? 0;
    if (S.local) open = (await S.engine.localTasks()).filter((x) => x.parent === t.uuid && !D.CLOSED.has(x.status)).length;
    return !open || window.confirm(`Esta tarea tiene ${open} subtarea(s) sin finalizar. ¿Finalizarla de todas formas?`);
}

async function changeStatus(t, statusKey) {
    if (!(await confirmCloseParent(t, statusKey))) {
        render();
        return false;
    }
    try {
        if (S.local) {
            await localStatus(t, statusKey);
            toast(`Estado: ${D.statusLabel(statusKey)}. Guardado en el dispositivo; se avisará al sincronizar.`);
            await afterLocalWrite();
        } else {
            const res = await api(`${API}/tareas/${t.uuid}/estado`, { body: { status: statusKey } });
            Object.assign(t, { status: res.status, revision: res.revision });
            toast(`Estado: ${D.statusLabel(res.status)}. Avisamos por correo a las personas relacionadas.`);
            afterOnlineWrite();
        }
        t.status = statusKey;
        t.overdue = D.isOverdue(t);
        render();
        return true;
    } catch (err) {
        if (await fallBackToLocal(err)) return changeStatus(t, statusKey);
        toast(err.message);
        render();
        return false;
    }
}

/* ───────── editor de tarea ───────── */

const taskForm = $('[data-task-form]');
const taskPanel = $('[data-panel="task"]');
field(taskForm, 'status').append(...D.STATUSES.map((s) => new Option(s.label, s.key)));
field(taskForm, 'prioridad').append(...D.PRIORITIES.map((p) => new Option(p.label, p.key)));

function fillLabels(calUuid, current) {
    const sel = field(taskForm, 'etiqueta');
    const labels = labelsOf(calUuid);
    sel.replaceChildren(new Option('Sin etiqueta', ''), ...labels.map((l) => new Option(l.nombre, l.id)));
    if (current?.id && !labels.some((l) => l.id === current.id)) sel.append(new Option(current.nombre, current.id));
    sel.value = current?.id ?? '';
}

async function ensureRecipients() {
    if (S.local) S.recipients ??= S.snap?.recipients ?? [];
    else S.recipients ??= (await api(cfg.recipients_url, { method: 'GET' })).recipients;
    return S.recipients;
}

function renderAssignees(selected, disabled) {
    const people = [{ user_id: cfg.me, name: `${cfg.me_name} (yo)` }, ...(S.recipients ?? [])];
    const q = $('[data-assignee-search]').value.trim().toLowerCase();
    $('[data-assignees]').replaceChildren(...people.filter((p) => !q || p.name.toLowerCase().includes(q) || selected.has(p.user_id)).map((p) => {
        const cb = el('input', { type: 'checkbox', checked: selected.has(p.user_id), disabled });
        cb.dataset.assignee = p.user_id;
        return el('label', { className: 'check' }, cb, el('span', { textContent: p.name }));
    }));
}

function attachmentHelp() {
    const a = cfg.adjuntos;
    $('[data-attach-help]').textContent = `Hasta ${a.max_por_tarea} archivos de ${a.max_mb} MB: ${a.extensiones.join(', ')}. Se cifran antes de subir y se eliminan del servidor a los ${a.dias} días.`;
}

async function renderAttachments() {
    const t = S.editing;
    const items = [];
    for (const a of t?.attachments ?? []) {
        let meta = { nombre: 'adjunto', tipo: '' };
        try {
            meta = await K.decryptFileMeta(t.key, t.uuid, a.uuid, a.meta_ciphertext);
        } catch {
            /* nombre ilegible */
        }
        const days = Math.max(0, Math.ceil((new Date(a.expires_at) - Date.now()) / 86400000));
        const li = el('li', { className: a.pending ? 'pending' : '' },
            svgIcon('#i-clip'),
            el('span', { className: 'att-name', textContent: meta.nombre }),
            el('span', { className: 'muted small', textContent: a.pending ? `${D.fmtSize(a.size)} · por subir al sincronizar` : `${D.fmtSize(a.size)} · se elimina en ${days} día(s)` }));
        const dl = el('button', { type: 'button', className: 'link', textContent: 'Descargar' });
        dl.dataset.download = a.uuid;
        li.append(dl);
        if (t.can.edit || (t.can.status && a.uploaded_by === cfg.me)) {
            const rm = el('button', { type: 'button', className: 'link danger-text', textContent: 'Quitar' });
            rm.dataset.removeAtt = a.uuid;
            li.append(rm);
        }
        items.push(li);
    }
    for (const f of S.pendingFiles) {
        const li = el('li', { className: 'pending' }, svgIcon('#i-clip'), el('span', { className: 'att-name', textContent: f.name }),
            el('span', { className: 'muted small', textContent: `${D.fmtSize(f.size)} · se subirá al guardar` }));
        const rm = el('button', { type: 'button', className: 'link danger-text', textContent: 'Quitar' });
        rm.dataset.removePending = f.name;
        li.append(rm);
        items.push(li);
    }
    $('[data-attachments]').replaceChildren(...items);
    const count = (t?.attachments?.length ?? 0) + S.pendingFiles.length;
    $('[data-attach-btn]').hidden = !(t ? t.can.status : true) || count >= cfg.adjuntos.max_por_tarea;
}

async function openTask(t, day = null, { parent = null } = {}) {
    if (t?.error) return toast('No se pudo descifrar esta tarea.');
    try {
        await ensureRecipients();
    } catch (err) {
        return toast(err.message);
    }
    S.editing = t;
    S.newParent = t ? null : parent;
    S.pendingFiles = [];
    taskForm.reset();
    const canEdit = !t || t.can.edit;
    const canStatus = !t || t.can.status;
    const isSub = !!(t?.parent || parent);
    $('[data-task-heading]').textContent = !t ? (parent ? 'Nueva subtarea' : 'Nueva tarea') : `${canEdit ? 'Editar ' : ''}${isSub ? 'subtarea' : 'tarea'}`.replace(/^./, (c) => c.toUpperCase());
    $('[data-parent-line]').hidden = !isSub;
    if (isSub) {
        const btn = $('[data-open-parent]');
        btn.textContent = parent?.data?.titulo ?? parentTitleOf(t) ?? 'tarea principal';
        btn.dataset.uuid = parent?.uuid ?? t.parent;
    }
    $('[data-task-origin]').textContent = t
        ? [t.created_by ? `Creada por ${t.created_by.name}` : null, `agenda de ${t.agenda_owner}`, t.via === 'responsable' ? 'te la asignaron (no tienes acceso a esa agenda)' : null].filter(Boolean).join(' · ')
        : '';

    const calSel = field(taskForm, 'calendar');
    const editable = editableCalendars();
    calSel.replaceChildren(...editable.map((c) => new Option(c.permission === 'owner' ? `${c.meta.nombre} (mía)` : `${c.meta.nombre} · ${c.owner_name}`, c.uuid)));
    calSel.value = t?.calendar ?? parent?.calendar ?? S.own.uuid;
    $('[data-calendar-field]').hidden = !!t || !!parent || editable.length < 2;

    let start = t?.start ?? new Date((day ?? new Date()).getFullYear(), (day ?? new Date()).getMonth(), (day ?? new Date()).getDate(), day ? 9 : new Date().getHours() + 1, 0);
    if (!t && parent) {
        // subtarea: por defecto, el mismo día y 2 horas antes de la tarea principal (no antes de las 08:00 ni en el pasado)
        const p = parent.start;
        start = new Date(p.getFullYear(), p.getMonth(), p.getDate(), Math.max(8, parent.all_day ? 9 : p.getHours() - 2), 0);
        if (start < new Date()) start = new Date(new Date().setMinutes(0, 0, 0) + 3600000);
    }
    field(taskForm, 'titulo').value = t?.data?.titulo ?? '';
    field(taskForm, 'fecha').value = D.ymd(start);
    field(taskForm, 'hora').value = t?.all_day ? '' : D.hm(start);
    field(taskForm, 'fecha_fin').value = t?.end && !D.sameDay(t.start, t.end) ? D.ymd(t.end) : '';
    field(taskForm, 'hora_fin').value = t?.end && !t.all_day ? D.hm(t.end) : '';
    field(taskForm, 'all_day').checked = !!t?.all_day;
    field(taskForm, 'status').value = t?.status ?? 'pendiente';
    field(taskForm, 'prioridad').value = t?.data?.prioridad ?? 'normal';
    field(taskForm, 'notas').value = t?.data?.notas ?? '';
    fillLabels(calSel.value, t?.data?.etiqueta ?? parent?.data?.etiqueta);

    for (const c of taskForm.elements) {
        if (c.tagName === 'FIELDSET') continue; // deshabilitarlo bloquearía también adjuntos y descargas
        if (c.name === 'status') c.disabled = !canStatus;
        else if (c.type !== 'file' && c.type !== 'search' && c.type !== 'button' && c.type !== 'submit') c.disabled = !canEdit;
    }
    syncAllDay();
    $('[data-assignee-search]').value = '';
    renderAssignees(new Set((t?.assignees ?? []).map((a) => a.user_id)), !canEdit);
    $('[data-action="delete-task"]').hidden = !t || !canEdit;
    $('[data-task-submit]').hidden = !canStatus;
    $('[data-task-submit]').textContent = canEdit ? 'Guardar' : 'Guardar estado';
    attachmentHelp();
    await renderAttachments();
    await renderSubtasks(t);
    openPanel('task');
    if (canEdit) field(taskForm, 'titulo').focus();
}

function syncAllDay() {
    const allDay = field(taskForm, 'all_day').checked;
    field(taskForm, 'hora').disabled = allDay || field(taskForm, 'titulo').disabled;
    field(taskForm, 'hora_fin').disabled = allDay || field(taskForm, 'titulo').disabled;
}
field(taskForm, 'all_day').addEventListener('change', syncAllDay);
field(taskForm, 'calendar').addEventListener('change', (e) => fillLabels(e.target.value, null));
$('[data-assignee-search]').addEventListener('input', () => {
    const selected = new Set($$('[data-assignee]', taskForm).filter((c) => c.checked).map((c) => Number(c.dataset.assignee)));
    renderAssignees(selected, !!S.editing && !S.editing.can.edit);
});
$('[data-action="new-task"]').addEventListener('click', () => openTask(null, S.view === 'day' ? S.anchor : null));

function readTaskForm() {
    const titulo = field(taskForm, 'titulo').value.trim();
    if (!titulo) throw new Error('Escribe un título.');
    const fecha = field(taskForm, 'fecha').value;
    if (!fecha) throw new Error('Elige una fecha.');
    const allDay = field(taskForm, 'all_day').checked;
    const hora = field(taskForm, 'hora').value;
    if (!allDay && !hora) throw new Error('Indica la hora de inicio o marca "Todo el día".');
    const [y, m, d] = fecha.split('-').map(Number);
    const [hh, mm] = allDay ? [0, 0] : hora.split(':').map(Number);
    const start = new Date(y, m - 1, d, hh, mm);
    let end = null;
    const fechaFin = field(taskForm, 'fecha_fin').value || (field(taskForm, 'hora_fin').value ? fecha : '');
    if (fechaFin) {
        const [y2, m2, d2] = fechaFin.split('-').map(Number);
        const hf = field(taskForm, 'hora_fin').value;
        const [h2, n2] = allDay || !hf ? [23, 59] : hf.split(':').map(Number);
        end = new Date(y2, m2 - 1, d2, h2, n2);
        if (end < start) throw new Error('El término debe ser posterior al inicio.');
    }
    const parentTask = S.newParent;
    const calUuid = S.editing?.calendar ?? parentTask?.calendar ?? field(taskForm, 'calendar').value;
    const parentUuid = S.editing?.parent ?? parentTask?.uuid ?? null;
    const labelId = field(taskForm, 'etiqueta').value;
    const lab = labelsOf(calUuid).find((l) => l.id === labelId) ?? (S.editing?.data?.etiqueta?.id === labelId ? S.editing.data.etiqueta : null);
    return {
        calUuid, start, end, allDay,
        status: field(taskForm, 'status').value,
        parentUuid,
        data: {
            titulo,
            notas: field(taskForm, 'notas').value.trim(),
            prioridad: field(taskForm, 'prioridad').value,
            etiqueta: lab ? { id: lab.id, nombre: lab.nombre, color: lab.color } : null,
            // copia del título de la tarea principal: la lee también un responsable sin acceso a la agenda
            ...(parentUuid ? { principal: { titulo: parentTask?.data?.titulo ?? S.editing?.data?.principal?.titulo ?? parentTitleOf(S.editing) } } : {}),
        },
        assignees: $$('[data-assignee]', taskForm).filter((c) => c.checked).map((c) => Number(c.dataset.assignee)),
    };
}

function publicKeyOf(id) {
    if (id === cfg.me) return S.keys.public_key;
    return S.recipients.find((r) => r.user_id === id)?.public_key;
}

taskForm.addEventListener('submit', async (e) => {
    e.preventDefault();
    const t = S.editing;
    const parentAfter = S.newParent ?? (t?.parent ? S.tasks.get(t.parent) : null);
    try {
        if (t && !t.can.edit) {
            // responsable sin permiso de edición: solo estado y adjuntos
            const st = field(taskForm, 'status').value;
            if (st !== t.status && !(await confirmCloseParent(t, st))) return;
            await busy(taskForm, 'Guardando…', async () => {
                if (st !== t.status) await changeStatus(t, st);
                await uploadPending(t);
            });
            closePanels();
            return loadTasks();
        }
        const f = readTaskForm();
        if (t && f.status !== t.status && !(await confirmCloseParent(t, f.status))) return;
        const cal = S.calendars.get(f.calUuid);
        const uuid = t?.uuid ?? crypto.randomUUID();
        const assigneeKeys = Object.fromEntries(f.assignees.map((id) => [id, publicKeyOf(id)]).filter(([, k]) => k));
        let offline = false;
        await busy(taskForm, 'Cifrando…', async () => {
            const sealed = await K.sealTask({ calKey: cal.key, calUuid: f.calUuid, taskUuid: uuid, data: f.data, taskKey: t?.key ?? null, assigneeKeys });
            const body = {
                starts_at: f.start.toISOString(), ends_at: f.end ? f.end.toISOString() : null, all_day: f.allDay,
                status: f.status, ciphertext: sealed.ciphertext, calendar_key: sealed.calendar_key, assignees: sealed.assignees,
            };
            const target = { ...(t ?? {}), uuid, key: sealed.taskKey, attachments: t?.attachments ?? [], can: t?.can ?? { edit: true, status: true } };
            if (!S.local) {
                try {
                    if (t) await api(`${API}/tareas/${uuid}`, { method: 'PUT', body: { ...body, revision: t.revision } });
                    else await api(`${API}/tareas`, { body: { ...body, uuid, ...(f.parentUuid ? { parent: f.parentUuid } : { calendar: f.calUuid }) } });
                    await uploadPending(target);
                    afterOnlineWrite();
                    return;
                } catch (err) {
                    if (!(await fallBackToLocal(err))) throw err;
                }
            }
            offline = true;
            await localSave(t, f, uuid, body);
            await uploadPending(target);
        });
        if (offline) await afterLocalWrite();
        const changedStatus = t && t.status !== f.status;
        const what = f.parentUuid ? 'Subtarea' : 'Tarea';
        closePanels();
        await loadTasks();
        toast(offline ? `${what} guardada en el dispositivo. Se subirá al volver la señal.`
            : t ? (changedStatus ? `${what} guardada. Avisamos del cambio de estado por correo.` : `${what} guardada.`)
                : f.assignees.some((id) => id !== cfg.me) ? `${what} creada. Avisamos a los responsables por correo.` : `${what} creada.`);
        // al crear o editar una subtarea se vuelve a su tarea principal
        if (parentAfter) {
            const p = S.tasks.get(parentAfter.uuid) ?? parentAfter;
            if (!p.error) await openTask(p);
        }
    } catch (err) {
        if (err.data?.conflict) {
            closePanels();
            await loadTasks();
            return toast(err.message);
        }
        status(taskPanel, err.message, 'error');
    }
});

$('[data-action="delete-task"]').addEventListener('click', async () => {
    const t = S.editing;
    const subs = t?.subtasks?.total ? ` y sus ${t.subtasks.total} subtarea(s)` : '';
    if (!t || !window.confirm(`¿Eliminar «${t.data.titulo}»${subs}${t.attachments.length ? ' con sus adjuntos' : ''}? No se puede deshacer.`)) return;
    try {
        if (S.local) {
            await localDelete(t);
            await afterLocalWrite();
        } else {
            try {
                await api(`${API}/tareas/${t.uuid}`, { method: 'DELETE' });
                afterOnlineWrite();
            } catch (err) {
                if (!(await fallBackToLocal(err))) throw err;
                await localDelete(t);
                await afterLocalWrite();
            }
        }
        S.tasks.delete(t.uuid);
        closePanels();
        render();
        toast('Tarea eliminada.');
    } catch (err) {
        status(taskPanel, err.message, 'error');
    }
});

/* ───────── adjuntos ───────── */

$('[data-attach-input]').addEventListener('change', async (e) => {
    const files = [...e.target.files];
    e.target.value = '';
    const t = S.editing;
    const room = cfg.adjuntos.max_por_tarea - (t?.attachments?.length ?? 0) - S.pendingFiles.length;
    const problems = [];
    if (files.length > room) problems.push(`Solo puedes agregar ${Math.max(0, room)} archivo(s) más a esta tarea.`);
    for (const f of files.slice(0, Math.max(0, room))) {
        const msg = D.checkFile(f, cfg.adjuntos);
        if (msg) {
            problems.push(msg);
            continue;
        }
        const bytes = new Uint8Array(await f.arrayBuffer());
        if (!D.sniffOk(D.extOf(f.name), bytes)) {
            problems.push(`«${f.name}»: el contenido no corresponde a un archivo .${D.extOf(f.name)} válido.`);
            continue;
        }
        S.pendingFiles.push({ name: f.name, size: f.size, type: f.type, bytes });
    }
    status(taskPanel, problems.join(' '), problems.length ? 'error' : 'info');
    await renderAttachments();
});

async function uploadPending(t) {
    for (const f of S.pendingFiles) {
        const attUuid = crypto.randomUUID();
        const { blob, meta_ciphertext } = await K.encryptFile(t.key, t.uuid, attUuid, f.bytes, { nombre: f.name, tipo: f.type || 'application/octet-stream' });
        if (S.local) {
            await localAttach(t, attUuid, blob, meta_ciphertext);
            continue;
        }
        const form = new FormData();
        form.append('uuid', attUuid);
        form.append('meta_ciphertext', meta_ciphertext);
        form.append('archivo', new Blob([blob], { type: 'application/octet-stream' }), 'adjunto.bin');
        await upload(`${API}/tareas/${t.uuid}/adjuntos`, form);
    }
    S.pendingFiles = [];
}

$('[data-attachments]').addEventListener('click', async (e) => {
    const t = S.editing;
    const pending = e.target.dataset.removePending;
    if (pending) {
        S.pendingFiles = S.pendingFiles.filter((f) => f.name !== pending);
        return renderAttachments();
    }
    const dl = e.target.dataset.download;
    if (dl) {
        try {
            const a = t.attachments.find((x) => x.uuid === dl);
            // primero la copia del dispositivo (sin conexión o recién adjuntado); si no, el servidor
            let data = S.engine && S.linked ? await S.engine.getFile(dl) : null;
            if (!data) {
                if (S.local) throw new Error('Este adjunto no está guardado en el dispositivo.');
                const res = await fetch(`${API}/adjuntos/${dl}`, { credentials: 'same-origin', headers: { 'X-Requested-With': 'XMLHttpRequest' } });
                if (!res.ok) throw new Error(res.status === 410 ? 'El adjunto venció y fue eliminado.' : 'No se pudo descargar el adjunto.');
                data = await res.arrayBuffer();
            }
            const meta = await K.decryptFileMeta(t.key, t.uuid, dl, a.meta_ciphertext);
            const bytes = await K.decryptFile(t.key, t.uuid, dl, data);
            download(bytes, meta.nombre, 'application/octet-stream'); // se descarga, nunca se abre en la página
        } catch (err) {
            status(taskPanel, err.message, 'error');
        }
        return;
    }
    const rm = e.target.dataset.removeAtt;
    if (rm && window.confirm('¿Quitar este adjunto? Se eliminará del servidor.')) {
        try {
            if (S.local) {
                await localDetach(t, rm);
                await afterLocalWrite();
            } else {
                await api(`${API}/adjuntos/${rm}`, { method: 'DELETE' });
                afterOnlineWrite();
            }
            t.attachments = t.attachments.filter((a) => a.uuid !== rm);
            await renderAttachments();
        } catch (err) {
            status(taskPanel, err.message, 'error');
        }
    }
});

/* ───────── compartir ───────── */

const sharePanel = $('[data-panel="share"]');
const shareForm = $('[data-share-form]');
const inviteForm = $('[data-invite-form]');

function shareRow({ name, email, badge, action, id, kind }) {
    const li = $('#share-row-template').content.firstElementChild.cloneNode(true);
    li.querySelector('[data-f="name"]').textContent = name;
    li.querySelector('[data-f="email"]').textContent = email;
    li.querySelector('[data-f="permission"]').textContent = badge;
    const btn = li.querySelector('[data-act="remove"]');
    btn.textContent = action;
    btn.dataset.id = id;
    btn.dataset.kind = kind;
    return li;
}

const permText = (p) => (p === 'edit' ? 'Ver y editar' : 'Solo ver');
const INV_STATUS = { pendiente: 'esperando aprobación del administrador', aprobada: 'aprobada · esperando que active su cuenta', rechazada: 'rechazada por el administrador' };

function renderShares() {
    const shares = S.own.shares ?? [];
    $('[data-share-list]').replaceChildren(...shares.map((s) => shareRow({
        name: s.name, email: s.email + (s.active ? '' : ' · cuenta suspendida'), badge: permText(s.permission), action: 'Quitar acceso', id: s.user_id, kind: 'access',
    })));
    $('[data-share-empty]').hidden = shares.length > 0;
    $('[data-invitations]').replaceChildren(...S.invitations.map((i) => shareRow({
        name: i.name, email: `${i.email} · ${INV_STATUS[i.status] ?? i.status}`, badge: permText(i.permission), action: i.status === 'rechazada' ? 'Descartar' : 'Cancelar', id: i.id, kind: 'invitation',
    })));
    const shared = new Set(shares.map((s) => s.user_id));
    field(shareForm, 'user_id').replaceChildren(
        new Option(S.recipients.length ? 'Elige una persona…' : 'No hay otras cuentas activas', ''),
        ...S.recipients.map((r) => new Option(`${r.name} (${r.email})${shared.has(r.user_id) ? ' — ya tiene acceso: cambiar permiso' : ''}`, String(r.user_id))),
    );
    $('[data-recipient-fp]').textContent = '—';
}

async function refreshShares() {
    const st = await api(API, { method: 'GET' });
    S.own.shares = st.own.shares;
    S.invitations = st.invitations;
    renderShares();
}

$('[data-action="share"]').addEventListener('click', async () => {
    if (S.local) return toast('Compartir tu agenda requiere conexión.');
    try {
        await ensureRecipients();
        await refreshShares();
    } catch (err) {
        return toast(err.message);
    }
    openPanel('share');
});

field(shareForm, 'user_id').addEventListener('change', async (e) => {
    const r = S.recipients.find((x) => String(x.user_id) === e.target.value);
    $('[data-recipient-fp]').textContent = r ? await C.fingerprint(r.public_key) : '—';
});

shareForm.addEventListener('submit', async (e) => {
    e.preventDefault();
    const r = S.recipients.find((x) => String(x.user_id) === field(shareForm, 'user_id').value);
    if (!r) return status(sharePanel, 'Elige una persona.', 'error');
    try {
        await busy(shareForm, 'Compartiendo…', async () => {
            const sealed_key = await K.sealKey(S.own.key, r.public_key);
            await api(`${API}/${S.own.uuid}/compartir`, { body: { user_id: r.user_id, sealed_key, permission: field(shareForm, 'permission').value } });
        });
        await refreshShares();
        status(sharePanel, `Listo: ${r.name} ya puede ver tu agenda. Le avisamos por correo.`, 'ok');
    } catch (err) {
        status(sharePanel, err.message, 'error');
    }
});

inviteForm.addEventListener('submit', async (e) => {
    e.preventDefault();
    const name = field(inviteForm, 'name').value.trim();
    const email = field(inviteForm, 'email').value.trim();
    if (!name || !/^[^\s@]+@[^\s@]+\.[^\s@]{2,}$/.test(email)) return status(sharePanel, 'Escribe el nombre y un correo válido.', 'error');
    try {
        await busy(inviteForm, 'Enviando…', () => api(`${API}/${S.own.uuid}/invitar`, { body: { name, email, permission: field(inviteForm, 'permission').value } }));
        inviteForm.reset();
        await refreshShares();
        status(sharePanel, `Solicitud enviada. Un administrador debe aprobar la invitación de ${name}.`, 'ok');
    } catch (err) {
        status(sharePanel, err.message, 'error');
    }
});

sharePanel.addEventListener('click', async (e) => {
    const btn = e.target.closest('[data-act="remove"]');
    if (!btn) return;
    try {
        if (btn.dataset.kind === 'access') {
            const s = S.own.shares.find((x) => String(x.user_id) === btn.dataset.id);
            if (!window.confirm(`¿Quitar el acceso de ${s.name} a tu agenda? Seguirá viendo las tareas en que sea responsable.`)) return;
            await api(`${API}/${S.own.uuid}/revocar`, { body: { user_id: s.user_id } });
        } else {
            await api(`${API}/invitaciones/${btn.dataset.id}`, { method: 'DELETE' });
        }
        await refreshShares();
    } catch (err) {
        status(sharePanel, err.message, 'error');
    }
});

/* ───────── mi agenda: etiquetas y resumen ───────── */

const settingsForm = $('[data-settings-form]');

function labelRow(l = { id: '', nombre: '', color: 'azul' }) {
    const row = el('div', { className: 'label-row' });
    row.dataset.id = l.id;
    const sw = el('span', { className: 'swatch' });
    sw.dataset.color = l.color;
    const name = el('input', { type: 'text', value: l.nombre, maxLength: 40, placeholder: 'Nombre de la etiqueta' });
    name.setAttribute('aria-label', 'Nombre de la etiqueta');
    const color = el('select');
    color.setAttribute('aria-label', 'Color');
    color.append(...D.COLORS.map((c) => new Option(c.label, c.key, false, c.key === l.color)));
    color.addEventListener('change', () => (sw.dataset.color = color.value));
    const rm = el('button', { type: 'button', className: 'icon-btn danger', title: 'Quitar etiqueta' });
    rm.append(svgIcon('#i-trash'), el('span', { className: 'sr', textContent: 'Quitar etiqueta' }));
    rm.addEventListener('click', () => row.remove());
    row.append(sw, name, color, rm);
    return row;
}

$('[data-action="settings"]').addEventListener('click', () => {
    field(settingsForm, 'nombre').value = S.own.meta.nombre;
    field(settingsForm, 'digest').checked = S.digest;
    $('[data-label-rows]').replaceChildren(...(S.own.meta.etiquetas ?? []).map(labelRow));
    openPanel('settings');
});
$('[data-action="add-label"]').addEventListener('click', () => {
    const row = labelRow();
    $('[data-label-rows]').append(row);
    row.querySelector('input').focus();
});

settingsForm.addEventListener('submit', async (e) => {
    e.preventDefault();
    if (S.local) return status($('[data-panel="settings"]'), 'Cambiar la agenda requiere conexión.', 'error');
    const nombre = field(settingsForm, 'nombre').value.trim();
    if (!nombre) return status($('[data-panel="settings"]'), 'Escribe un nombre para la agenda.', 'error');
    const used = new Set();
    const etiquetas = $$('.label-row', settingsForm).map((r) => {
        const n = r.querySelector('input').value.trim();
        if (!n) return null;
        let id = r.dataset.id || n.toLowerCase().normalize('NFD').replace(/[̀-ͯ]/g, '').replace(/[^a-z0-9]+/g, '-').replace(/^-|-$/g, '') || 'etiqueta';
        while (used.has(id)) id += '-2';
        used.add(id);
        return { id, nombre: n, color: r.querySelector('select').value };
    }).filter(Boolean);
    const meta = { ...S.own.meta, nombre, etiquetas };
    try {
        await busy(settingsForm, 'Guardando…', async () => {
            if (JSON.stringify(meta) !== JSON.stringify(S.own.meta)) {
                const meta_ciphertext = await K.encryptCalendarMeta(S.own.key, S.own.uuid, meta);
                const res = await api(`${API}/${S.own.uuid}`, { method: 'PUT', body: { meta_ciphertext, revision: S.own.revision } });
                S.own.revision = res.revision;
                S.own.meta = meta;
                S.calendars.get(S.own.uuid).meta = meta;
            }
            const digest = field(settingsForm, 'digest').checked;
            if (digest !== S.digest) S.digest = (await api(`${API}/preferencias`, { method: 'PUT', body: { digest } })).digest;
        });
        closePanels();
        renderFilterOptions();
        render();
        toast('Agenda actualizada.');
    } catch (err) {
        status($('[data-panel="settings"]'), err.message, 'error');
    }
});

/* ───────── exportar ───────── */

const exportForm = $('[data-export-form]');

function exportTasks() {
    const { from, to } = D.viewRange(S.view, S.anchor);
    return visibleTasks().filter((t) => inRange(t, from, to) && !t.error);
}

$('[data-action="export"]').addEventListener('click', () => {
    const { from, to } = D.viewRange(S.view, S.anchor);
    $('[data-export-range]').textContent = `${D.shortDate(from)} al ${D.shortDate(D.addDays(to, -1))}`;
    $('[data-export-count]').textContent = `${exportTasks().length} tarea(s)`;
    openPanel('export');
});

exportForm.addEventListener('submit', async (e) => {
    e.preventDefault();
    const formato = exportForm.querySelector('input[name=formato]:checked').value;
    const withNotes = field(exportForm, 'notas').checked;
    const tasks = exportTasks();
    const header = withNotes ? D.EXPORT_HEADER : D.EXPORT_HEADER.slice(0, -1);
    const rows = tasks.map((t) => {
        const r = D.exportRow(t);
        return withNotes ? r : r.slice(0, -1);
    });
    const name = `calendario-${D.ymd(D.viewRange(S.view, S.anchor).from)}`;
    if (formato === 'csv') download('﻿' + toDelimited(header, rows, ','), `${name}.csv`, 'text/csv;charset=utf-8');
    else if (formato === 'txt') download('﻿' + toDelimited(header, rows, '\t'), `${name}.txt`, 'text/plain;charset=utf-8');
    else {
        const subtitle = `${companyName() || 'Bóveda'} · ${D.viewTitle(S.view, S.anchor)} · exportado el ${new Date().toLocaleString('es-CL')} · ${rows.length} tarea(s)`;
        download(buildPdf({ title: 'Calendario de tareas', subtitle, header, rows }), `${name}.pdf`, 'application/pdf');
    }
    try {
        await api(`${API}/exportado`, { body: { formato, cantidad: rows.length } });
    } catch {
        /* la descarga ya ocurrió */
    }
    closePanels();
    toast(`Se descargó ${formato.toUpperCase()} con ${rows.length} tarea(s).`);
});

/* ───────── enlaces #tarea/<uuid> (desde los correos) ───────── */

async function openFromHash() {
    const m = window.location.hash.match(/^#tarea\/([0-9a-f-]{36})$/i);
    if (!m) return;
    history.replaceState?.(null, '', window.location.pathname);
    try {
        let t = S.tasks.get(m[1]);
        if (!t) {
            const raw = S.local ? await S.engine.getTask(m[1]) : (await api(`${API}/tareas/${m[1]}`, { method: 'GET' })).task;
            if (!raw) throw new Error('sin datos');
            t = await decryptTask(raw);
            S.anchor = t.start;
            await go(S.view, t.start);
            t = S.tasks.get(t.uuid) ?? t;
        }
        await openTask(t);
    } catch {
        toast('No tienes acceso a esa tarea o ya fue eliminada.');
    }
}
window.addEventListener('hashchange', () => S.ready && openFromHash());

/* ───────── subtareas ───────── */

async function loadSubtasks(t) {
    let raws;
    if (S.local) raws = (await S.engine.localTasks()).filter((x) => x.parent === t.uuid);
    else {
        try {
            raws = (await api(`${API}/tareas/${t.uuid}`, { method: 'GET' })).subtasks;
        } catch (err) {
            if (!(await fallBackToLocal(err))) throw err;
            raws = (await S.engine.localTasks()).filter((x) => x.parent === t.uuid);
        }
    }
    const subs = await Promise.all(raws.map(decryptTask));
    for (const s of subs) s.parentTitle = t.data?.titulo ?? '';
    return subs.sort(D.sortTasks);
}

async function renderSubtasks(t) {
    const box = $('[data-subtasks-box]');
    S.subtasks = [];
    if (!t || t.parent || t.via !== 'agenda' || t.error) {
        box.hidden = true;
        return;
    }
    box.hidden = false;
    $('[data-action="add-subtask"]').hidden = !t.can.subtasks;
    let subs = [];
    try {
        subs = await loadSubtasks(t);
    } catch {
        /* sin lista: se muestra vacía */
    }
    S.subtasks = subs;
    const done = subs.filter((x) => D.CLOSED.has(x.status)).length;
    $('[data-subtasks-progress]').textContent = subs.length ? `· ${done} de ${subs.length} finalizadas` : '';
    $('[data-subtasks-hint]').hidden = subs.length > 0;
    $('[data-subtasks]').replaceChildren(...subs.map((x) => {
        const li = el('li', { className: 'subtask' });
        li.dataset.status = x.status;
        const cb = el('input', { type: 'checkbox', checked: x.status === 'finalizada', disabled: !x.can.status || x.error });
        cb.dataset.subCheck = x.uuid;
        cb.setAttribute('aria-label', `Finalizar «${x.data?.titulo ?? ''}»`);
        const name = el('button', { type: 'button', className: 'link sub-title', textContent: x.data?.titulo || '(sin título)' });
        name.dataset.openSub = x.uuid;
        const meta = [`${D.shortDate(x.start).slice(0, 5)} ${x.all_day ? '' : D.hm(x.start)}`.trim(), D.statusLabel(x.status)];
        if (x.assignees.length) meta.push(x.assignees.map((a) => a.name).join(', '));
        if (D.isOverdue(x)) meta.push('atrasada');
        li.append(cb, el('span', { className: 'st-dot' }), el('span', { className: 'sub-body' }, name, el('span', { className: 'muted small', textContent: meta.join(' · ') })));
        return li;
    }));
}

$('[data-subtasks]').addEventListener('click', (e) => {
    const uuid = e.target.closest('[data-open-sub]')?.dataset.openSub;
    const sub = uuid && S.subtasks.find((x) => x.uuid === uuid);
    if (sub) openTask(sub);
});
$('[data-subtasks]').addEventListener('change', async (e) => {
    const uuid = e.target.dataset.subCheck;
    const sub = uuid && S.subtasks.find((x) => x.uuid === uuid);
    if (!sub) return;
    const parent = S.editing;
    await changeStatus(sub, e.target.checked ? 'finalizada' : 'pendiente');
    await loadTasks();
    if (parent && S.editing === parent) await renderSubtasks(S.tasks.get(parent.uuid) ?? parent);
});
$('[data-action="add-subtask"]').addEventListener('click', () => {
    const parent = S.editing;
    if (parent) openTask(null, null, { parent });
});
$('[data-open-parent]').addEventListener('click', async (e) => {
    const uuid = e.currentTarget.dataset.uuid;
    let p = S.tasks.get(uuid);
    try {
        if (!p) {
            const raw = S.local ? await S.engine.getTask(uuid) : (await api(`${API}/tareas/${uuid}`, { method: 'GET' })).task;
            if (raw) p = await decryptTask(raw);
        }
    } catch {
        /* sin acceso a la tarea principal (responsable externo) */
    }
    if (p && !p.error) openTask(p);
    else toast('No tienes acceso a la tarea principal; solo a esta subtarea.');
});

/* ───────── sin conexión: copia local y bandeja de salida ───────── */

const isNetworkError = (err) => err instanceof TypeError || err?.name === 'TypeError';

async function initEngine() {
    if (S.engine !== null) return;
    S.engine = false;
    if (!globalThis.indexedDB) return;
    try {
        const engine = await import(/* @vite-ignore */ ENGINE_URL);
        const dev = await engine.device();
        if (dev && dev.user_id !== cfg.me) await engine.wipe();   // otra cuenta usó este navegador
        else S.linked = dev?.token ? dev : null;
        S.engine = engine;
        // la página vino del servidor (no de la copia guardada) si es reciente y hay señal
        S.bootOnline = navigator.onLine !== false && (!cfg.rendered_at || Date.now() / 1000 - cfg.rendered_at < 180);
        if (S.linked && !S.bootOnline) S.local = true;
    } catch {
        S.engine = false;
    }
}

/** Ante un error de red con el dispositivo vinculado, se sigue trabajando con la copia local. */
async function fallBackToLocal(err) {
    if (!isNetworkError(err) || !S.linked || !S.engine) return false;
    if (!S.local) {
        S.local = true;
        S.snap = await S.engine.snapshot();
        S.recipients = S.recipients ?? S.snap?.recipients ?? [];
        toast('Sin conexión: sigues trabajando con la copia de este dispositivo.');
    }
    return true;
}

let syncTimer = null;
function afterOnlineWrite() {
    if (!S.linked) return;
    clearTimeout(syncTimer);
    syncTimer = setTimeout(() => runSync({ quiet: true }), 1500);   // mantener la copia local al día
}

async function afterLocalWrite() {
    await updatePill();
    if (navigator.onLine !== false) {
        runSync({ quiet: false });
    } else {
        try {
            const reg = await navigator.serviceWorker?.ready;
            await reg?.sync?.register(SYNC_TAG);   // Android: se sube aunque la app esté cerrada
        } catch {
            /* sin Background Sync: se sube al volver a abrir la app */
        }
    }
}

const baseOf = (raw) => ({
    ciphertext: raw.ciphertext, starts_at: raw.starts_at, ends_at: raw.ends_at, all_day: raw.all_day, status: raw.status,
    status_changed_at: raw.status_changed_at ?? null, assignees: (raw.assignees ?? []).map((a) => a.user_id), revision: raw.revision,
});
const nameOf = (id) => (id === cfg.me ? cfg.me_name : (S.recipients ?? []).find((r) => r.user_id === id)?.name ?? `#${id}`);

async function pendingFor(uuid) {
    return (await S.engine.outbox()).filter((o) => o.uuid === uuid && o.status === 'pending');
}

/** Guarda la tarea en el dispositivo y deja el cambio en la bandeja (un cambio pendiente por tarea). */
async function localSave(t, f, uuid, body) {
    const E = S.engine;
    const now = new Date().toISOString();
    const fields = {
        starts_at: body.starts_at, ends_at: body.ends_at, all_day: body.all_day, status: body.status,
        ciphertext: body.ciphertext, calendar_key: body.calendar_key,
        assignees: Object.keys(body.assignees).map(Number).map((id) => ({ user_id: id, name: nameOf(id) })),
    };
    if (!t) {
        const cal = S.calendars.get(f.calUuid);
        await E.putTask({
            uuid, calendar: f.calUuid, agenda_owner: cal?.owner_name ?? cfg.me_name, parent: f.parentUuid ?? null,
            subtasks: f.parentUuid ? null : { total: 0, open: 0 }, status_changed_at: now, overdue: false, revision: 1,
            sealed_key: null, created_by: { id: cfg.me, name: cfg.me_name }, attachments: [],
            can: { edit: true, status: true, subtasks: !f.parentUuid }, via: 'agenda', _local: true, ...fields,
        });
        await E.queue({ type: 'task.create', uuid, data: { ...body, ...(f.parentUuid ? { parent: f.parentUuid } : { calendar: f.calUuid }) } });
        if (f.parentUuid) {
            const p = await E.getTask(f.parentUuid);
            if (p?.subtasks) await E.putTask({ ...p, subtasks: { total: p.subtasks.total + 1, open: p.subtasks.open + (D.CLOSED.has(body.status) ? 0 : 1) } });
        }
        return;
    }
    const raw = (await E.getTask(uuid)) ?? null;
    const ops = await pendingFor(uuid);
    const create = ops.find((o) => o.type === 'task.create');
    const update = ops.find((o) => o.type === 'task.update');
    const st = ops.find((o) => o.type === 'task.status');
    if (create) await E.resolveOp(create.seq, { ...create, at: now, data: { ...create.data, ...body } });
    else if (update) await E.resolveOp(update.seq, { ...update, at: now, data: { ...body, revision: update.data.revision } });
    // la base es cómo estaba la tarea en el servidor antes del primer cambio sin conexión
    else await E.queue({ type: 'task.update', uuid, data: { ...body, revision: st?.base?.revision ?? t.revision }, base: st?.base ?? baseOf(raw ?? t) });
    if (st && !create) await E.removeOp(st.seq);   // el estado ya va en la edición
    await E.putTask({ ...(raw ?? {}), ...fields, uuid, status_changed_at: body.status !== t.status ? now : raw?.status_changed_at ?? null, _local: true });
}

async function localStatus(t, statusKey) {
    const E = S.engine;
    const now = new Date().toISOString();
    const ops = await pendingFor(t.uuid);
    const carrier = ops.find((o) => o.type === 'task.create' || o.type === 'task.update');
    const st = ops.find((o) => o.type === 'task.status');
    const raw = (await E.getTask(t.uuid)) ?? null;
    if (carrier) await E.resolveOp(carrier.seq, { ...carrier, at: now, data: { ...carrier.data, status: statusKey } });
    else if (st) await E.resolveOp(st.seq, { ...st, at: now, data: { status: statusKey } });
    else await E.queue({ type: 'task.status', uuid: t.uuid, data: { status: statusKey }, base: raw ? baseOf(raw) : null });
    if (raw) await E.putTask({ ...raw, status: statusKey, status_changed_at: now, _local: true });
}

async function localDelete(t) {
    const E = S.engine;
    const all = await E.outbox();
    const neverSynced = all.some((o) => o.uuid === t.uuid && o.type === 'task.create');
    const children = (await E.localTasks()).filter((x) => x.parent === t.uuid).map((x) => x.uuid);
    const affected = new Set([t.uuid, ...children]);
    for (const o of all) {
        if (affected.has(o.uuid) || affected.has(o.task)) {
            await E.removeOp(o.seq);
            if (o.type === 'attachment.add') await E.removeFile(o.uuid);
        }
    }
    if (!neverSynced) await E.queue({ type: 'task.delete', uuid: t.uuid, data: {} });
    for (const uuid of affected) await E.removeTask(uuid);
}

async function localAttach(t, attUuid, blob, meta_ciphertext) {
    const E = S.engine;
    await E.putFile(attUuid, blob);
    await E.queue({ type: 'attachment.add', uuid: attUuid, task: t.uuid, data: { meta_ciphertext } });
    const raw = await E.getTask(t.uuid);
    if (raw) {
        raw.attachments = [...(raw.attachments ?? []), {
            uuid: attUuid, meta_ciphertext, size: blob.length, uploaded_by: cfg.me, pending: true,
            expires_at: new Date(Date.now() + cfg.adjuntos.dias * 86400000).toISOString(),
        }];
        await E.putTask(raw);
    }
    await afterLocalWrite();
}

async function localDetach(t, attUuid) {
    const E = S.engine;
    const add = (await E.outbox()).find((o) => o.type === 'attachment.add' && o.uuid === attUuid);
    if (add) {
        await E.removeOp(add.seq);
        await E.removeFile(attUuid);
    } else {
        await E.queue({ type: 'attachment.delete', uuid: attUuid, data: {} });
    }
    const raw = await E.getTask(t.uuid);
    if (raw) await E.putTask({ ...raw, attachments: (raw.attachments ?? []).filter((a) => a.uuid !== attUuid) });
}

/* ───────── sincronización ───────── */

let syncing = false;
async function runSync({ quiet = false } = {}) {
    if (!S.linked || !S.engine || syncing) return null;
    syncing = true;
    try {
        let r = await S.engine.sync();
        if (r.conflicts && S.vaultKey && (await resolveConflicts())) r = await S.engine.sync();
        await handleSyncResult(r, { quiet });
        return r;
    } finally {
        syncing = false;
    }
}

async function handleSyncResult(r, { quiet = false } = {}) {
    if (r.status === 'revoked') {
        S.linked = null;
        toast('Este dispositivo fue desvinculado: se borraron sus datos locales.');
        if (S.local) S.local = !S.bootOnline;
    }
    if (!quiet || r.pushed || r.status === 'error') notifyResult(r);
    if (S.local) {
        S.snap = (await S.engine.snapshot()) ?? S.snap;
        if (S.ready) await loadTasks();
    } else if (r.pushed && S.ready) {
        await loadTasks();
    }
    await updatePill();
    if (!$('[data-panel="sync"]').hidden) await renderSyncPanel();
}

/** Aviso: en pantalla si la app está abierta; notificación del sistema si está en segundo plano. */
async function notifyResult(r) {
    if (!S.engine || r.status === 'unlinked') return;
    const { title, body } = S.engine.resultMessage(r);
    toast(`${title}. ${body}`);
    try {
        if (document.hidden && globalThis.Notification?.permission === 'granted') {
            const reg = await navigator.serviceWorker?.ready;
            await reg?.showNotification(title, { body, tag: 'boveda-sync', icon: '/icons/icon-192.png' });
        }
    } catch {
        /* sin notificaciones */
    }
}

/** Fusiona en este dispositivo las ediciones que chocaron con cambios de otra persona. */
async function resolveConflicts() {
    let merged = 0;
    for (const op of (await S.engine.outbox()).filter((o) => o.status === 'conflict' && o.type === 'task.update' && o.server)) {
        try {
            const server = op.server;
            const srv = await decryptTask(server);
            if (srv.error) continue;
            const base = op.base?.ciphertext ? await K.decryptTask(srv.key, op.uuid, op.base.ciphertext).catch(() => ({})) : {};
            const mine = await K.decryptTask(srv.key, op.uuid, op.data.ciphertext);
            const data = D.mergeTaskData(base, mine, srv.data, { who: cfg.me_name, at: new Date(op.at) });
            const fields = D.mergeTaskFields(op.base ?? {}, { ...op.data, assignees: Object.keys(op.data.assignees ?? {}) }, { ...server, assignees: server.assignees.map((a) => a.user_id) }, op.at);
            const assignees = {};
            for (const id of fields.assignees) {
                const pub = publicKeyOf(id);
                if (pub) assignees[id] = await K.sealKey(srv.key, pub);
            }
            const body = {
                starts_at: fields.starts_at, ends_at: fields.ends_at, all_day: fields.all_day, status: fields.status,
                ciphertext: await K.encryptTask(srv.key, op.uuid, data), calendar_key: server.calendar_key, assignees, revision: server.revision,
            };
            await S.engine.resolveOp(op.seq, { ...op, data: body, base: baseOf(server), merged: true });
            await S.engine.putTask({ ...server, ...body, assignees: fields.assignees.map((id) => ({ user_id: id, name: nameOf(id) })), _local: true });
            merged++;
        } catch {
            /* queda para revisión manual */
        }
    }
    return merged;
}

async function updatePill() {
    const pill = $('[data-sync-pill]');
    if (!S.linked || !S.engine) {
        pill.hidden = true;
        return;
    }
    const pending = await S.engine.pendingCount();
    const last = await S.engine.lastResult();
    pill.hidden = false;
    const problems = last?.status === 'error' || last?.errors || last?.conflicts;
    pill.dataset.state = S.local ? 'offline' : problems ? 'error' : pending ? 'pending' : 'ok';
    pill.textContent = S.local
        ? `Sin conexión${pending ? ` · ${pending} por subir` : ''}`
        : problems ? 'Sincronización con errores'
            : pending ? `${pending} cambio(s) por subir`
                : `Sincronizado${last?.at ? ` ${D.hm(new Date(last.at))}` : ''}`;
}

async function registerServiceWorker() {
    if (!navigator.serviceWorker) return;
    await navigator.serviceWorker.register('/sw.js', { type: 'module', scope: '/' });
    const reg = await navigator.serviceWorker.ready;
    // guarda la página y sus archivos para abrir la app sin señal
    const urls = [window.location.pathname, ...performance.getEntriesByType('resource').map((r) => r.name)]
        .filter((u) => { try { return new URL(u, window.location.origin).origin === window.location.origin; } catch { return false; } });
    reg.active?.postMessage({ type: 'precache', urls });
}

navigator.serviceWorker?.addEventListener?.('message', async (e) => {
    if (e.data?.type === 'sync-result') await handleSyncResult(e.data.result, { quiet: !e.data.result.pushed && e.data.result.status === 'ok' });
});

window.addEventListener('online', async () => {
    if (!S.linked) return;
    if (S.local && S.bootOnline) {
        S.local = false;   // la página es fresca: se vuelve al modo en línea
        toast('Conexión recuperada.');
    }
    await runSync({ quiet: false });
    if (!S.local && S.ready) await loadTasks();
});
window.addEventListener('offline', () => updatePill());
const syncEvery = setInterval(() => {
    if (S.linked && S.ready && !document.hidden && navigator.onLine !== false) runSync({ quiet: true });
}, 5 * 60 * 1000);
syncEvery?.unref?.();

/* ───────── panel "Trabajar sin conexión" ───────── */

const syncPanel = $('[data-panel="sync"]');
const linkForm = $('[data-link-form]');
const OP_LABELS = { 'task.create': 'Nueva tarea', 'task.update': 'Edición', 'task.status': 'Cambio de estado', 'task.delete': 'Eliminación', 'attachment.add': 'Adjunto', 'attachment.delete': 'Quitar adjunto' };

async function renderSyncPanel() {
    const linked = !!S.linked;
    linkForm.hidden = linked;
    $('[data-linked]', syncPanel).hidden = !linked;
    if (!linked) {
        linkForm.querySelector('button[type=submit]').disabled = S.local || !S.engine;
        if (!S.engine) status(syncPanel, 'Este navegador no permite guardar datos para usar sin conexión.', 'error');
        else if (S.local) status(syncPanel, 'Para vincular este dispositivo necesitas conexión.', 'error');
        return;
    }
    const dev = await S.engine.device();
    const last = await S.engine.lastResult();
    const ops = await S.engine.outbox();
    $('[data-sync-device]').textContent = dev?.name ?? '—';
    $('[data-sync-expires]').textContent = dev?.expires_at ? D.shortDate(new Date(dev.expires_at)) : '—';
    $('[data-sync-last]').textContent = last?.at ? `${D.shortDate(new Date(last.at))} ${D.hm(new Date(last.at))}` : 'nunca';
    $('[data-sync-pending]').textContent = String(ops.length);
    $('[data-sync-result]').textContent = last ? Object.values(S.engine.resultMessage(last)).join('. ') : '';
    const problems = ops.filter((o) => o.status !== 'pending');
    $('[data-review]').hidden = problems.length === 0;
    $('[data-review-list]').replaceChildren(...problems.map((o) => {
        const task = S.tasks.get(o.uuid) ?? S.tasks.get(o.task);
        const li = el('li', {},
            el('span', {}, el('strong', { textContent: `${OP_LABELS[o.type] ?? o.type}${task ? ` · ${task.data?.titulo ?? ''}` : ''}` }),
                el('span', { className: 'muted small', textContent: ` ${o.status === 'conflict' ? 'Otra persona cambió la tarea; se fusionará al sincronizar.' : o.error ?? ''}` })));
        const retry = el('button', { type: 'button', className: 'link', textContent: 'Reintentar' });
        retry.dataset.retry = o.seq;
        const drop = el('button', { type: 'button', className: 'link danger-text', textContent: 'Descartar' });
        drop.dataset.drop = o.seq;
        li.append(retry, drop);
        return li;
    }));
    $('[data-action="sync-now"]').disabled = navigator.onLine === false;
}

$$('[data-action="sync-panel"]').forEach((b) => b.addEventListener('click', async () => {
    openPanel('sync');
    await renderSyncPanel();
}));

linkForm.addEventListener('submit', async (e) => {
    e.preventDefault();
    const name = field(linkForm, 'name').value.trim();
    const code = field(linkForm, 'code').value.replace(/\D/g, '');
    if (!name || code.length !== 6) return status(syncPanel, 'Escribe un nombre y el código de 6 dígitos de Google Authenticator.', 'error');
    try {
        await busy(linkForm, 'Vinculando…', async () => {
            const res = await api(`${API}/dispositivos`, { body: { name, code } });
            await S.engine.wipe();
            await S.engine.linkDevice({ token: res.token, ...res.device, user_id: cfg.me });
            S.linked = await S.engine.device();
            try {
                await navigator.storage?.persist?.();   // que Android no borre la copia por falta de espacio
                if (globalThis.Notification?.permission === 'default') await Notification.requestPermission();
            } catch {
                /* opcional */
            }
            await registerServiceWorker().catch(() => {});
            const r = await S.engine.sync();
            if (r.status !== 'ok') throw new Error(S.engine.resultMessage(r).body);
        });
        linkForm.reset();
        const n = (await S.engine.localTasks()).length;
        status(syncPanel, `Listo: ${n} tarea(s) guardadas en este dispositivo. Ya puedes usar el calendario sin conexión.`, 'ok');
        await updatePill();
        await renderSyncPanel();
    } catch (err) {
        status(syncPanel, err.message, 'error');
    }
});

$('[data-action="sync-now"]').addEventListener('click', async () => {
    status(syncPanel, 'Sincronizando…');
    const r = await runSync({ quiet: false });
    status(syncPanel, r ? Object.values(S.engine.resultMessage(r)).join('. ') : '', r?.status === 'ok' ? 'ok' : 'error');
});

$('[data-action="unlink"]').addEventListener('click', async () => {
    const pending = await S.engine.pendingCount();
    if (!window.confirm(pending ? `Hay ${pending} cambio(s) sin subir que se perderán. ¿Desvincular de todas formas?` : '¿Desvincular este dispositivo? Se borrará la copia local de tus tareas.')) return;
    await S.engine.unlink();
    navigator.serviceWorker?.controller?.postMessage({ type: 'forget' });
    S.linked = null;
    await updatePill();
    if (S.local) {
        status(syncPanel, 'Dispositivo desvinculado. Recarga la página con conexión para seguir.', 'ok');
        return;
    }
    await renderSyncPanel();
    status(syncPanel, 'Dispositivo desvinculado y copia local borrada.', 'ok');
});

$('[data-review-list]').addEventListener('click', async (e) => {
    const seq = Number(e.target.dataset.retry ?? e.target.dataset.drop);
    if (!seq) return;
    const op = (await S.engine.outbox()).find((o) => o.seq === seq);
    if (!op) return;
    if (e.target.dataset.drop) {
        if (!window.confirm('¿Descartar este cambio? No se subirá al servidor.')) return;
        await S.engine.removeOp(seq);
        if (op.type === 'task.create') await S.engine.removeTask(op.uuid);
        if (op.type === 'attachment.add') await S.engine.removeFile(op.uuid);
    } else {
        await S.engine.resolveOp(seq, op);
        await runSync({ quiet: false });
    }
    if (S.local) await loadTasks();
    await renderSyncPanel();
    await updatePill();
});

/* ───────── paneles, bloqueo y arranque ───────── */

root.querySelectorAll('[data-action="close"]').forEach((b) => b.addEventListener('click', closePanels));
document.addEventListener('keydown', (e) => {
    if (e.key === 'Escape' && panels.some((p) => !p.hidden)) closePanels();
});

async function fetchKeys() {
    if (S.keys) return S.keys;
    try {
        if (S.local) throw new TypeError('sin conexión');
        S.keys = await api(cfg.keys_url, { method: 'GET' });
    } catch (err) {
        const snap = S.linked ? await S.engine.snapshot() : null;
        if (!snap?.keys || !isNetworkError(err)) throw err;
        S.local = true;
        S.keys = snap.keys;   // llaves protegidas: sin la contraseña maestra no sirven
    }
    return S.keys;
}

function showLocked() {
    stopAutoLock();
    closePanels();
    Object.assign(S, { ready: false, vaultKey: null, privateKey: null, own: null, tasks: new Map() });
    S.calendars.clear();
    $('[data-cal-view]').replaceChildren();
    unlockedView.hidden = true;
    lockedForm.hidden = false;
    lockBtn.hidden = true;
    field(lockedForm, 'password').focus();
}

async function showUnlocked() {
    lockedForm.hidden = true;
    unlockedView.hidden = false;
    lockBtn.hidden = false;
    stopAutoLock = startAutoLock(cfg.auto_lock_minutes, showLocked);
    try {
        await loadState();
    } catch (err) {
        if (!(await fallBackToLocal(err))) throw err;
        await loadState();
    }
    try {
        await ensureRecipients();
        renderFilterOptions();
    } catch {
        /* sin lista de personas: se reintenta al abrir una tarea */
    }
    S.ready = true;
    await go();
    await openFromHash();
    if (S.linked) {
        registerServiceWorker().catch(() => {});
        if (navigator.onLine !== false) runSync({ quiet: true });
    }
}

lockedForm.addEventListener('submit', async (e) => {
    e.preventDefault();
    await initEngine();
    try {
        await busy(lockedForm, 'Desbloqueando…', async () => {
            const keys = await fetchKeys();
            const { wrapKey } = await C.deriveFromPassword(field(lockedForm, 'password').value, keys.kdf_salt, keys.kdf_iterations);
            let unlocked;
            try {
                unlocked = await C.unlockVault(wrapKey, keys);
            } catch {
                throw new Error('La contraseña maestra no es correcta.');
            }
            S.vaultKey = unlocked.vaultKey;
            S.privateKey = unlocked.privateKey;
            await storeVaultKey(unlocked.vaultKey);
        });
        field(lockedForm, 'password').value = '';
        status(lockedForm, '');
        await showUnlocked();
    } catch (err) {
        status(lockedForm, err.message, 'error');
    }
});

lockBtn.addEventListener('click', () => {
    clearVaultKey();
    showLocked();
});

loadPrefs();
(async () => {
    await initEngine();
    const vaultKey = await loadVaultKey();
    if (!vaultKey) return showLocked();
    try {
        const keys = await fetchKeys();
        S.vaultKey = vaultKey;
        S.privateKey = await C.openPrivateKey(vaultKey, keys.protected_private_key, 'private-key');
        await showUnlocked();
    } catch {
        clearVaultKey();
        showLocked();
    }
})();
