import * as C from '../crypto/vault-crypto.js';
import * as L from '../crypto/lists-crypto.js';
import * as K from '../crypto/calendar-crypto.js';
import { api, ApiError } from '../lib/http.js';
import { clearVaultKey, loadVaultKey, startAutoLock, storeVaultKey } from '../lib/session-keys.js';
import { busy, readConfig, status } from '../lib/ui.js';
import { isEmail, isPhone, listFields } from '../data/fields.js';
import { excludedBy } from '../data/personas.js';
import * as V from '../data/ventas.js';
import { setupQuotes } from './ventas-cotizaciones.js';
import { setupFollowups } from './ventas-seguimientos.js';

/*
 * Módulo Ventas. Las fichas de los prospectos se descifran y cifran en este navegador con la llave de la
 * base "Leads" de cada vendedor; el servidor solo recibe sobres cifrados y los metadatos del embudo.
 * Los datos se insertan siempre con textContent / new Option (nunca innerHTML).
 */

const root = document.getElementById('ventas');
const cfg = readConfig(root);
const $ = (sel, el = root) => el.querySelector(sel);
const $$ = (sel, el = root) => [...el.querySelectorAll(sel)];
const field = (form, name) => form.elements.namedItem(name);
const el = (tag, props = {}, ...children) => {
    const n = Object.assign(document.createElement(tag), props);
    for (const c of children) if (c !== null && c !== undefined && c !== false) n.append(c);
    return n;
};

const API = '/api/ventas';
const S = {
    vaultKey: null, privateKey: null, keys: null,
    state: null, bases: new Map(), leads: [], team: new Map(),
    view: 'board', editing: null, calendar: undefined, org: null, dragging: null,
};
const lockedForm = $('[data-state="locked"]');
const unlockedView = $('[data-state="unlocked"]');
const lockBtn = document.querySelector('[data-action="lock"]');
const leadForm = $('[data-lead-form]');
const leadPanel = $('[data-panel="lead"]');
const isSupervisor = () => S.state?.rol === 'supervisor';
const ETAPAS = cfg.etapas;
const cerrada = (k) => !!ETAPAS[k]?.cerrada;
let stopAutoLock = () => {};
let toastTimer;
let returnFocus = null;

/* ───────── utilidades ───────── */

function toast(message) {
    const t = $('[data-toast]');
    t.textContent = message;
    t.hidden = false;
    clearTimeout(toastTimer);
    toastTimer = setTimeout(() => (t.hidden = true), 5000);
}

const fmtDate = (iso) => {
    if (!iso) return '';
    try {
        return new Date(iso).toLocaleDateString('es-CL', { day: '2-digit', month: 'short' });
    } catch {
        return iso;
    }
};
const plural = (n, one, many) => `${n.toLocaleString('es-CL')} ${n === 1 ? one : many}`;
const nameOf = (id) => S.team.get(Number(id))?.name ?? 'Otra persona';
const options = (select, entries, keep = true) => {
    const first = keep ? [...select.options].filter((o) => o.value === '') : [];
    select.replaceChildren(...first, ...entries.map(([v, t]) => new Option(t, v)));
};
const errMsg = (err) => (err instanceof ApiError || err instanceof Error ? err.message : 'No se pudo completar la operación.');

/* ───────── carga ───────── */

async function openBase(b) {
    const base = { ...b, key: null, meta: null };
    try {
        if (b.permission === 'owner') base.key = await L.openOwnListKey(S.vaultKey, S.privateKey, b.uuid, b.owner_key);
        else if (b.sealed_key) base.key = await L.openSharedListKey(S.privateKey, b.sealed_key);
        if (base.key) base.meta = await L.decryptMeta(base.key, b.uuid, b.meta_ciphertext);
    } catch {
        base.key = null;
    }
    return base;
}

/** Primera vez: crea la base Leads propia, sellada para los supervisores y la llave de la organización. */
async function createOwnBase(st) {
    const uuid = crypto.randomUUID();
    const meta = V.leadsMeta({ nombreBase: cfg.nombre_base, ownerName: cfg.user_name, empresa: cfg.empresa, campos: cfg.campos });
    const { listKey, payload } = await L.createList(S.vaultKey, uuid, meta);
    const accesos = {};
    for (const s of st.supervisores) if (s.id !== cfg.user_id) accesos[s.id] = await L.sealListKey(listKey, s.public_key);
    const org_key = st.org_public_key ? await L.sealListKey(listKey, st.org_public_key) : null;
    await api(`${API}/base`, { body: { ...payload, org_key, accesos } });
}

/** Sellos pendientes: supervisores nombrados después, o bases sin copia para la organización. */
async function completePending(st) {
    const byBase = new Map();
    for (const p of st.pendientes) {
        if (!byBase.has(p.base)) byBase.set(p.base, []);
        byBase.get(p.base).push(p);
    }
    for (const [uuid, items] of byBase) {
        const base = S.bases.get(uuid);
        if (!base?.key) continue;
        try {
            const accesos = {};
            let org_key = null;
            for (const p of items) {
                if (p.org) org_key = await L.sealListKey(base.key, p.public_key);
                else accesos[p.user_id] = await L.sealListKey(base.key, p.public_key);
            }
            await api(`${API}/base/${uuid}/sellar`, { body: { accesos, org_key } });
        } catch {
            /* se reintenta la próxima vez */
        }
    }
}

/** Campos nuevos en config/ventas.php → se agregan a la ficha de la base propia. */
async function syncFields(base) {
    const merged = V.mergeFields(base.meta, cfg.campos);
    if (!merged) return;
    try {
        const meta_ciphertext = await L.encryptMeta(base.key, base.uuid, merged);
        const res = await api(`${API}/base/${base.uuid}`, { method: 'PUT', body: { meta_ciphertext, revision: base.revision } });
        Object.assign(base, { meta: merged, revision: res.revision });
    } catch {
        /* sin cambios: se usan los campos actuales */
    }
}

async function loadRecords(base) {
    if (!base.key) return [];
    const res = await api(`${API}/base/${base.uuid}/registros`, { method: 'GET' });
    const out = [];
    for (const r of res.records) {
        try {
            out.push({ uuid: r.uuid, values: await L.decryptRecord(base.key, base.uuid, r.uuid, r.ciphertext), updated_at: r.updated_at });
        } catch {
            out.push({ uuid: r.uuid, values: { nombre: 'No se pudo descifrar este registro' }, broken: true });
        }
    }
    return out;
}

async function load() {
    let st = await api(cfg.state_url, { method: 'GET' });
    if (!st.mi_base) {
        try {
            await createOwnBase(st);
        } catch (err) {
            if (!err.data?.retry && err.status !== 409) throw err;
        }
        st = await api(cfg.state_url, { method: 'GET' });
    }
    S.state = st;
    S.team = new Map(st.equipo.map((u) => [u.id, u]));
    S.bases = new Map();
    for (const b of await Promise.all(st.bases.map(openBase))) S.bases.set(b.uuid, b);
    await completePending(st);
    const own = S.bases.get(st.mi_base);
    if (own?.key) await syncFields(own);

    const metaByUuid = new Map(st.leads.map((l) => [l.uuid, l]));
    const leads = [];
    for (const base of S.bases.values()) {
        const records = await loadRecords(base).catch(() => []);
        for (const r of records) {
            const meta = metaByUuid.get(r.uuid);
            metaByUuid.delete(r.uuid);
            leads.push({ ...V.mergeLead(meta, r), base: base.uuid, vendedor_id: base.owner_id, record_updated_at: r.updated_at });
        }
    }
    // prospectos de bases que este navegador aún no puede abrir (p. ej. supervisor recién nombrado)
    for (const meta of metaByUuid.values()) leads.push({ ...V.mergeLead(meta, null), locked: true });
    S.leads = leads;
    FU.setState(st);
    FU.backfillGreetings();
    await QT.load().catch(() => {});
    await loadInbox();
    renderSetupNote();
    renderAll();
}

function renderSetupNote() {
    const note = $('[data-setup-note]');
    const locked = [...S.bases.values()].filter((b) => !b.key);
    const pending = S.leads.filter((l) => l.pending && !l.locked).length;
    const parts = [];
    if (locked.length) parts.push(`Aún no tienes la llave de ${plural(locked.length, 'base', 'bases')} (${locked.map((b) => b.owner_name).join(', ')}). Se comparte sola cuando esa persona o un supervisor abra Ventas.`);
    if (pending) parts.push(`${plural(pending, 'registro importado aparece', 'registros importados aparecen')} en la etapa Nuevo: al guardarlos o moverlos quedan en el embudo.`);
    note.textContent = parts.join(' ');
    note.hidden = !parts.length;
}

/* ───────── vistas ───────── */

function filters() {
    return Object.fromEntries($$('[data-filter]').map((i) => [i.dataset.filter, i.value]));
}

function visibleLeads() {
    const f = filters();
    return V.filterLeads(S.leads, f).filter((l) => f.seguimiento !== 'vencidos' || !cerrada(l.etapa));
}

function renderAll() {
    const leads = visibleLeads();
    renderSummary(leads);
    $('[data-empty]').hidden = S.leads.length > 0;
    $('[data-count]').textContent = S.leads.length ? (leads.length === S.leads.length ? plural(leads.length, 'prospecto', 'prospectos') : `${leads.length} de ${plural(S.leads.length, 'prospecto', 'prospectos')}`) : '';
    const showData = S.leads.length > 0;
    $('[data-view="board"]').hidden = !(showData && S.view === 'board');
    $('[data-view="table"]').hidden = !(showData && S.view === 'table');
    if (S.view === 'board') renderBoard(leads);
    else renderTable(leads);
}

function renderSummary(leads) {
    const s = V.summary(leads, ETAPAS);
    $('[data-sum="abiertos"]').textContent = s.abiertos.toLocaleString('es-CL');
    $('[data-sum="monto"]').textContent = V.moneyBag(s.montoAbierto);
    const venc = $('[data-sum="vencidos"]');
    venc.textContent = s.vencidos.toLocaleString('es-CL');
    venc.classList.toggle('is-late', s.vencidos > 0);
    $('[data-sum="ganados"]').textContent = s.ganados ? `${s.ganados} · ${V.moneyBag(s.montoGanado)}` : '0';
    $('[data-sum="tasa"]').textContent = s.tasaCierre === null ? '—' : `${s.tasaCierre} %`;
}

function cardMeta(l) {
    const meta = el('span', { className: 'meta' });
    if (l.temperatura) meta.append(el('span', { className: `temp ${l.temperatura}`, textContent: cfg.temperaturas[l.temperatura] }));
    if (l.monto_estimado != null) meta.append(el('span', { textContent: V.formatMoney(l.monto_estimado, l.moneda) }));
    if (l.proximo_seguimiento_at && !cerrada(l.etapa)) {
        const late = V.isOverdue(l);
        meta.append(el('span', { className: late ? 'late' : '', textContent: `${late ? 'Vencido' : 'Seguir'} ${fmtDate(l.proximo_seguimiento_at)}` }));
    }
    if (isSupervisor()) meta.append(el('span', { textContent: nameOf(l.vendedor_id) }));
    return meta;
}

function renderBoard(leads) {
    const groups = V.groupByStage(leads, ETAPAS);
    const board = $('[data-board]');
    board.replaceChildren(...Object.entries(ETAPAS).map(([key, e]) => {
        const items = groups[key] ?? [];
        const sum = V.summary(items, { [key]: { cerrada: false } });
        const col = el('section', { className: `board-col${e.cerrada ? ' closed' : ''}` });
        col.dataset.stage = key;
        col.setAttribute('aria-label', `${e.nombre}: ${plural(items.length, 'prospecto', 'prospectos')}`);
        col.append(el('header', {}, el('h3', { textContent: e.nombre }), el('span', { textContent: `${items.length}${Object.keys(sum.montoAbierto).length ? ` · ${V.moneyBag(sum.montoAbierto)}` : ''}` })));
        const ol = el('ol');
        for (const l of items) {
            const card = el('button', { type: 'button', className: 'lead-card', draggable: !l.locked });
            card.dataset.uuid = l.uuid;
            card.append(
                el('strong', { className: l.locked ? 'locked' : '', textContent: l.locked ? 'Ficha aún no compartida contigo' : V.displayName(l.values) }),
                l.locked ? null : el('span', { className: 'sub', textContent: V.subtitle(l.values) }),
                cardMeta(l),
            );
            ol.append(el('li', {}, card));
        }
        col.append(ol);
        return col;
    }));
}

function renderTable(leads) {
    const vendorCol = isSupervisor();
    $('[data-col-vendor]').hidden = !vendorCol;
    const rows = [...leads].sort((a, b) => String(a.proximo_seguimiento_at || '9').localeCompare(String(b.proximo_seguimiento_at || '9')));
    $('[data-rows]').replaceChildren(...rows.map((l) => {
        const tr = el('tr');
        tr.dataset.uuid = l.uuid;
        tr.tabIndex = 0;
        const td = (text, label, cls = '') => {
            const c = el('td', { textContent: text, className: cls });
            c.dataset.label = label;
            return c;
        };
        const nameCell = td('', 'Prospecto');
        nameCell.append(el('strong', { textContent: l.locked ? 'Ficha aún no compartida contigo' : V.displayName(l.values) }));
        const sub = l.locked ? '' : V.subtitle(l.values);
        if (sub) nameCell.append(el('br'), el('span', { className: 'muted small', textContent: sub }));
        const late = V.isOverdue(l) && !cerrada(l.etapa);
        tr.append(
            nameCell,
            td(ETAPAS[l.etapa]?.nombre ?? l.etapa, 'Etapa'),
            td(l.temperatura ? cfg.temperaturas[l.temperatura] : '—', 'Temperatura', l.temperatura ? `temp ${l.temperatura}` : ''),
            td(l.monto_estimado != null ? V.formatMoney(l.monto_estimado, l.moneda) : '—', 'Monto'),
            td(l.proximo_seguimiento_at ? `${late ? 'Vencido · ' : ''}${fmtDate(l.proximo_seguimiento_at)}` : '—', 'Próximo seguimiento', late ? 'late' : ''),
            vendorCol ? td(nameOf(l.vendedor_id), 'Vendedor') : null,
            td(cfg.origenes[l.origen] ?? l.origen ?? '—', 'Origen'),
        );
        return tr;
    }));
}

/* ───────── tablero: arrastrar entre etapas ───────── */

const board = $('[data-board]');
board.addEventListener('click', (e) => {
    const card = e.target.closest('.lead-card');
    if (card) openLead(S.leads.find((l) => l.uuid === card.dataset.uuid));
});
board.addEventListener('dragstart', (e) => {
    const card = e.target.closest('.lead-card');
    if (!card) return;
    S.dragging = card.dataset.uuid;
    card.setAttribute('aria-grabbed', 'true');
    e.dataTransfer.effectAllowed = 'move';
    e.dataTransfer.setData('text/plain', card.dataset.uuid);
});
board.addEventListener('dragend', () => {
    S.dragging = null;
    $$('.board-col.drop').forEach((c) => c.classList.remove('drop'));
});
board.addEventListener('dragover', (e) => {
    const col = e.target.closest('.board-col');
    if (!col || !S.dragging) return;
    e.preventDefault();
    $$('.board-col.drop').forEach((c) => c !== col && c.classList.remove('drop'));
    col.classList.add('drop');
});
board.addEventListener('drop', async (e) => {
    const col = e.target.closest('.board-col');
    if (!col) return;
    e.preventDefault();
    col.classList.remove('drop');
    const lead = S.leads.find((l) => l.uuid === (S.dragging || e.dataTransfer.getData('text/plain')));
    S.dragging = null;
    if (!lead || lead.etapa === col.dataset.stage) return;
    // perder un prospecto pide el motivo: se abre la ficha con la etapa elegida
    if (col.dataset.stage === 'perdido') return openLead(lead, { etapa: 'perdido' });
    try {
        await saveMeta(lead, { etapa: col.dataset.stage });
        toast(`Movido a ${ETAPAS[col.dataset.stage].nombre}.`);
    } catch (err) {
        toast(errMsg(err));
    }
    renderAll();
});

$('[data-rows]').addEventListener('click', (e) => {
    const tr = e.target.closest('tr[data-uuid]');
    if (tr) openLead(S.leads.find((l) => l.uuid === tr.dataset.uuid));
});
$('[data-rows]').addEventListener('keydown', (e) => {
    const tr = e.target.closest('tr[data-uuid]');
    if (tr && (e.key === 'Enter' || e.key === ' ')) {
        e.preventDefault();
        openLead(S.leads.find((l) => l.uuid === tr.dataset.uuid));
    }
});

/** Cambia solo metadatos (p. ej. etapa). Un registro importado sin datos de Ventas se "adopta" al primer cambio. */
async function saveMeta(lead, body) {
    const res = lead.pending
        ? await api(`${API}/prospectos`, { body: { uuid: lead.uuid, base: lead.base, origen: 'importacion', ...body } })
        : await api(`${API}/prospectos/${lead.uuid}`, { method: 'PUT', body: { ...body, updated_at: lead.updated_at } });
    Object.assign(lead, res.lead, { pending: false });
}

/* ───────── ficha ───────── */

function baseFor(lead) {
    return S.bases.get(lead?.base ?? S.state.mi_base);
}

function fieldInput(f, value) {
    const name = `f_${f.key}`;
    let input;
    if (f.type === 'textarea') {
        input = el('textarea', { name, rows: 4, maxLength: 10000, value: value ?? '' });
    } else if (f.type === 'select') {
        input = el('select', { name });
        input.append(new Option('—', ''), ...(f.options ?? []).map((o) => new Option(o, o)));
        if (value && !(f.options ?? []).includes(value)) input.append(new Option(value, value));
        input.value = value ?? '';
    } else if (f.type === 'bool') {
        const box = el('input', { type: 'checkbox', name, checked: value === true || value === 'Sí' });
        return el('label', { className: 'check' }, box, ` ${f.label}`);
    } else {
        const type = { email: 'email', tel: 'tel', url: 'url', number: 'number', date: 'date' }[f.type] ?? 'text';
        input = el('input', { type, name, maxLength: 500, value: value ?? '', autocomplete: 'off' });
        if (f.type === 'number') input.step = 'any';
    }
    return el('label', { className: `field${f.type === 'textarea' || f.key === 'c_resumen_conversacion' ? ' full' : ''}` }, el('span', { textContent: f.key === 'comentarios' ? 'Notas' : f.label }), input);
}

function renderFields(base, values) {
    const fields = listFields(base?.meta);
    $('[data-lead-fields]').replaceChildren(...fields.map((f) => fieldInput(f, values?.[f.key])));
    return fields;
}

function readValues(fields) {
    const v = {};
    for (const f of fields) {
        const input = field(leadForm, `f_${f.key}`);
        if (!input) continue;
        if (f.type === 'bool') {
            if (input.checked) v[f.key] = true;
        } else {
            const val = input.value.trim();
            if (val) v[f.key] = val;
        }
    }
    return v;
}

const dateOnly = (iso) => (iso ? V.localDate(new Date(iso)) : '');

function fillOwnerSelect(lead) {
    const wrap = $('[data-owner-field]');
    const sel = field(leadForm, 'vendedor');
    const choices = [...S.bases.values()].filter((b) => b.key && S.team.get(b.owner_id)?.active !== false);
    wrap.hidden = !isSupervisor() || choices.length < 2 || lead?.locked;
    options(sel, choices.map((b) => [b.uuid, `${b.owner_name}${b.owner_id === cfg.user_id ? ' (tú)' : ''}`]), false);
    sel.value = lead?.base ?? S.state.mi_base;
    $('[data-owner-hint]').textContent = lead ? 'Al cambiarlo, la ficha se vuelve a cifrar para esa persona y se le avisa por correo.' : '';
}

function updateContactFields() {
    const canal = field(leadForm, 'contacto_canal').value;
    const needsDatum = canal && canal !== 'no_contactar';
    $('[data-contact-datum]').hidden = !needsDatum;
    $('[data-contact-consent]').hidden = !needsDatum;
    $('[data-contact-label]').textContent = canal === 'correo' ? 'Correo de contacto' : 'Número de contacto';
    if (needsDatum && !field(leadForm, 'contacto_dato').value) {
        field(leadForm, 'contacto_dato').value = V.contactDatum(canal, readValues(listFields(baseFor(S.editing?.lead)?.meta)));
    }
    $('[data-lost-field]').hidden = field(leadForm, 'etapa').value !== 'perdido';
}

function openLead(lead, preset = {}) {
    if (lead?.locked) return toast('Esta ficha aún no está compartida contigo. Se compartirá cuando el vendedor o un supervisor abra Ventas.');
    returnFocus = document.activeElement;
    S.editing = { lead: lead ?? null, fields: null };
    const base = baseFor(lead);
    S.editing.fields = renderFields(base, lead?.values);
    $('[data-lead-title]').textContent = lead ? V.displayName(lead.values) : 'Nuevo prospecto';
    $('[data-action="delete-lead"]').hidden = !lead;
    fillOwnerSelect(lead);

    const m = { etapa: 'nuevo', origen: 'manual', moneda: cfg.moneda_defecto, ...(lead ?? {}), ...preset };
    field(leadForm, 'etapa').value = m.etapa;
    field(leadForm, 'temperatura').value = m.temperatura ?? '';
    field(leadForm, 'motivo_perdida').value = m.motivo_perdida ?? '';
    field(leadForm, 'monto_estimado').value = m.monto_estimado ?? '';
    field(leadForm, 'moneda').value = m.moneda ?? cfg.moneda_defecto;
    field(leadForm, 'pais').value = m.pais ?? (lead ? '' : Object.keys(cfg.paises)[0] ?? '');
    field(leadForm, 'origen').value = m.origen ?? 'manual';
    field(leadForm, 'origen').disabled = !!lead && !lead.pending;
    field(leadForm, 'puntaje').value = m.puntaje ?? '';
    field(leadForm, 'proximo_seguimiento').value = lead ? dateOnly(m.proximo_seguimiento_at) : V.localDate(V.addDays(new Date(), cfg.seguimiento_dias));
    field(leadForm, 'ultimo_contacto').value = dateOnly(m.ultimo_contacto_at);
    field(leadForm, 'contacto_canal').value = m.contacto_canal ?? '';
    field(leadForm, 'contacto_dato').value = '';
    field(leadForm, 'contacto_consentimiento').checked = !!m.consentimiento_at;
    $('[data-consent-info]').textContent = m.consentimiento_at
        ? `Consentimiento registrado el ${new Date(m.consentimiento_at).toLocaleDateString('es-CL')}.`
        : m.contacto_canal === 'no_contactar' ? 'Pidió no ser contactado: no recibirá seguimientos automáticos.' : '';
    $('[data-calendar-check]').hidden = !cfg.calendar_url;
    QT.renderLeadQuotes(lead);
    status(leadForm, '');
    updateContactFields();
    FU.renderLead(lead, leadForm);
    leadPanel.hidden = false;
    leadForm.querySelector('input, select, textarea')?.focus();
}

function closeLead() {
    leadPanel.hidden = true;
    $('[data-lead-fields]').replaceChildren(); // no dejar datos descifrados en el DOM
    S.editing = null;
    if (returnFocus?.isConnected) returnFocus.focus();
    returnFocus = null;
}

leadForm.addEventListener('change', (e) => {
    if (['contacto_canal', 'etapa'].includes(e.target.name)) updateContactFields();
    if (e.target.name === 'contacto_canal') FU.renderLead(S.editing?.lead, leadForm);
});
$('[data-action="suggest-score"]').addEventListener('click', () => {
    const lead = { temperatura: field(leadForm, 'temperatura').value, monto_estimado: field(leadForm, 'monto_estimado').value || null,
        contacto_canal: field(leadForm, 'contacto_canal').value, values: readValues(S.editing.fields) };
    field(leadForm, 'puntaje').value = V.suggestScore(lead);
});
$('[data-action="contacted-today"]').addEventListener('click', () => {
    field(leadForm, 'ultimo_contacto').value = V.localDate(new Date());
    if (field(leadForm, 'etapa').value === 'nuevo') field(leadForm, 'etapa').value = 'contactado';
    const next = field(leadForm, 'proximo_seguimiento');
    if (!next.value || next.value <= V.localDate(new Date())) next.value = V.localDate(V.addDays(new Date(), cfg.seguimiento_dias));
});

function readMeta(lead) {
    const num = (v) => (v === '' || v == null ? null : Number(v));
    const monto = num(field(leadForm, 'monto_estimado').value);
    const body = {
        etapa: field(leadForm, 'etapa').value,
        temperatura: field(leadForm, 'temperatura').value || null,
        puntaje: num(field(leadForm, 'puntaje').value),
        pais: field(leadForm, 'pais').value || null,
        monto_estimado: monto,
        moneda: monto === null ? null : field(leadForm, 'moneda').value,
        motivo_perdida: field(leadForm, 'etapa').value === 'perdido' ? field(leadForm, 'motivo_perdida').value || null : null,
        proximo_seguimiento_at: V.followupIso(field(leadForm, 'proximo_seguimiento').value),
        ultimo_contacto_at: V.followupIso(field(leadForm, 'ultimo_contacto').value),
    };
    if (!lead || lead.pending) body.origen = field(leadForm, 'origen').value;
    const canal = field(leadForm, 'contacto_canal').value;
    const dato = field(leadForm, 'contacto_dato').value.trim();
    // el canal solo se envía si cambió (el dato completo no vuelve del servidor; se escribe de nuevo para cambiarlo)
    if (canal && (!lead || canal !== lead.contacto_canal || dato)) {
        body.contacto = { canal, dato: canal === 'no_contactar' ? null : dato, consentimiento: field(leadForm, 'contacto_consentimiento').checked };
        if (S.editing?.reactivar) body.contacto.reactivar = true;
    }
    return body;
}

function validate(values, body) {
    if (!V.displayName(values) || V.displayName(values) === 'Prospecto sin nombre') return 'Escribe al menos el nombre, la institución o el correo.';
    if (values.correo && !isEmail(values.correo)) return 'El correo no es válido.';
    for (const k of ['telefono', 'celular']) if (values[k] && !isPhone(values[k])) return 'Revisa el teléfono: usa solo números, espacios, + y guiones.';
    if (body.etapa === 'perdido' && !body.motivo_perdida) return 'Elige el motivo de la pérdida.';
    const c = body.contacto;
    if (c && c.canal !== 'no_contactar') {
        if (!c.dato) return c.canal === 'correo' ? 'Escribe el correo por el que quiere ser contactado.' : 'Escribe el número por el que quiere ser contactado.';
        if (c.canal === 'correo' ? !isEmail(c.dato) : !isPhone(c.dato)) return 'El dato de contacto no es válido para ese canal.';
        if (!c.consentimiento) return 'Marca que el cliente aceptó ser contactado por ese canal (Ley 21.719).';
    }
    return null;
}

/* ───────── calendario: seguimiento como tarea cifrada ───────── */

async function ownCalendar() {
    if (S.calendar !== undefined) return S.calendar;
    S.calendar = null;
    if (!cfg.calendar_url) return null;
    try {
        const st = await api(cfg.calendar_url, { method: 'GET' });
        if (st.own) S.calendar = { uuid: st.own.uuid, key: await K.openOwnCalendarKey(S.vaultKey, st.own.uuid, st.own.owner_key) };
    } catch {
        S.calendar = null;
    }
    return S.calendar;
}

/** Crea la tarea "Seguimiento: …" en el Calendario propio. Devuelve su uuid o null (sin Calendario, se avisa). */
async function followupTask(lead, values, whenIso, temperatura) {
    const cal = await ownCalendar();
    if (!cal) {
        toast('El seguimiento quedó en Ventas. Para crearlo también como tarea, abre una vez tu Calendario.');
        return null;
    }
    const taskUuid = crypto.randomUUID();
    const notas = [V.subtitle(values), `Prospecto en Ventas: ${location.origin}/ventas#p-${lead.uuid}`].filter(Boolean).join('\n');
    const sealed = await K.sealTask({ calKey: cal.key, calUuid: cal.uuid, taskUuid, data: { titulo: `Seguimiento: ${V.displayName(values)}`, notas, prioridad: temperatura === 'caliente' ? 'alta' : 'normal', etiqueta: null } });
    await api('/api/calendario/tareas', { body: {
        uuid: taskUuid, calendar: cal.uuid, starts_at: whenIso, ends_at: null, all_day: true, status: 'pendiente',
        ciphertext: sealed.ciphertext, calendar_key: sealed.calendar_key, assignees: {},
    } });
    if (lead.tarea_uuid) api(`/api/calendario/tareas/${lead.tarea_uuid}/estado`, { body: { status: 'finalizada' } }).catch(() => {});
    return taskUuid;
}

/* ───────── guardar ───────── */

leadForm.addEventListener('submit', async (e) => {
    e.preventDefault();
    const lead = S.editing.lead;
    const values = readValues(S.editing.fields);
    const body = { ...readMeta(lead), ...FU.leadExtras(lead, values, leadForm) };
    const problem = validate(values, body);
    if (problem) return status(leadForm, problem, 'error');
    const excl = excludedBy(values, S.state.exclusiones);
    if (excl && !window.confirm(`Esta persona pidió ${excl.tipo === 'oposicion' ? 'oponerse al tratamiento' : 'eliminar sus datos'} (solicitud ${excl.folio}). Por la Ley 21.719 no debería volver a cargarse. ¿Guardar de todos modos?`)) return;

    const targetBase = S.bases.get(isSupervisor() && !$('[data-owner-field]').hidden ? field(leadForm, 'vendedor').value : (lead?.base ?? S.state.mi_base));
    try {
        await busy(leadForm, 'Cifrando y guardando…', async () => {
            const uuid = lead?.uuid ?? crypto.randomUUID();
            const current = lead ? S.bases.get(lead.base) : targetBase;
            const draft = { ...(lead ?? {}), uuid };
            // tarea en el Calendario: solo si cambió la fecha y el prospecto queda en la cartera propia
            const changedFollowup = body.proximo_seguimiento_at && dateOnly(body.proximo_seguimiento_at) !== dateOnly(lead?.proximo_seguimiento_at);
            if (changedFollowup && field(leadForm, 'crear_tarea').checked && !$('[data-calendar-check]').hidden && targetBase.owner_id === cfg.user_id && !cerrada(body.etapa)) {
                try {
                    body.tarea_uuid = (await followupTask(draft, values, body.proximo_seguimiento_at, body.temperatura)) ?? undefined;
                } catch {
                    toast('El prospecto se guardó, pero no se pudo crear la tarea en el Calendario.');
                }
            }
            const ciphertext = await L.encryptRecord(current.key, current.uuid, uuid, values);
            const res = !lead || lead.pending
                ? await api(`${API}/prospectos`, { body: { ...body, uuid, base: current.uuid, ciphertext } })
                : await api(`${API}/prospectos/${uuid}`, { method: 'PUT', body: { ...body, ciphertext, updated_at: lead.updated_at } });
            const saved = { ...V.mergeLead(res.lead, { uuid, values }), base: current.uuid, vendedor_id: current.owner_id };
            if (body.seguimiento_pausado) S.followups.filter((f) => f.prospecto === uuid && f.estado === 'pendiente').forEach((f) => Object.assign(f, { estado: 'cancelado', motivo: 'Seguimientos pausados en la ficha.' }));
            if (lead) Object.assign(lead, saved);
            else S.leads.push(saved);

            if (targetBase.uuid !== current.uuid) {
                await reassign([lead ?? saved], targetBase, 'supervisor');
                toast(`Guardado y asignado a ${targetBase.owner_name}.`);
            } else {
                toast(lead ? 'Prospecto guardado.' : 'Prospecto creado.');
            }
        });
        closeLead();
        renderSetupNote();
        renderAll();
    } catch (err) {
        if (err.data?.conflict) {
            closeLead();
            await load();
            return toast(err.message);
        }
        // se había dado de baja de los correos: confirmar que volvió a aceptar
        if (err.data?.baja && S.editing && !S.editing.reactivar && window.confirm(`${err.message}\n\n¿Confirmas que volvió a aceptar recibir correos? Quedará registrado en Auditoría.`)) {
            S.editing.reactivar = true;
            return leadForm.requestSubmit();
        }
        status(leadForm, errMsg(err), 'error');
    }
});

$('[data-action="delete-lead"]').addEventListener('click', async () => {
    const lead = S.editing?.lead;
    if (!lead || !window.confirm(`¿Eliminar a «${V.displayName(lead.values)}» de Ventas y de la base Leads? No se puede deshacer.`)) return;
    try {
        if (lead.pending) await api(`${API}/prospectos`, { body: { uuid: lead.uuid, base: lead.base, origen: 'importacion' } }).then((r) => Object.assign(lead, r.lead));
        await api(`${API}/prospectos/${lead.uuid}`, { method: 'DELETE' });
        S.leads = S.leads.filter((l) => l !== lead);
        closeLead();
        renderAll();
        toast('Prospecto eliminado.');
    } catch (err) {
        status(leadForm, errMsg(err), 'error');
    }
});

/**
 * Reasigna: descifra cada ficha con la llave de su base y la vuelve a cifrar con la de destino (AAD distinto).
 * via 'supervisor' usa las llaves selladas para el supervisor; 'organizacion', las abiertas con la llave de la organización.
 */
async function reassign(leads, dest, via, keyOf = (uuid) => S.bases.get(uuid)?.key, extraQuotes = []) {
    const destKey = keyOf(dest.uuid);
    const prospectos = [];
    for (const l of leads) {
        const values = l.values ?? (await L.decryptRecord(keyOf(l.base), l.base, l.uuid, l.ciphertext));
        prospectos.push({ uuid: l.uuid, ciphertext: await L.encryptRecord(destKey, dest.uuid, l.uuid, values) });
    }
    // los datos cifrados de sus cotizaciones también se vuelven a cifrar para la base de destino
    const baseOf = new Map(leads.map((l) => [l.uuid, l.base]));
    const cotizaciones = await QT.reencrypt([...baseOf.keys()], keyOf, (uuid) => baseOf.get(uuid), dest, destKey, extraQuotes);
    let moved = 0;
    for (let i = 0; i < prospectos.length; i += cfg.max_reasignacion) {
        const batch = prospectos.slice(i, i + cfg.max_reasignacion);
        const ids = new Set(batch.map((p) => p.uuid));
        const res = await api(`${API}/reasignar`, { body: { destino: dest.uuid, via, prospectos: batch,
            cotizaciones: cotizaciones.filter((q) => ids.has(q.prospecto)).map(({ uuid, ciphertext }) => ({ uuid, ciphertext })) } });
        moved += res.reasignados;
    }
    for (const l of leads) Object.assign(l, { base: dest.uuid, vendedor_id: dest.owner_id, tarea_uuid: null, pending: false });
    for (const q of cotizaciones) Object.assign(QT.quoteByUuid(q.uuid) ?? {}, { base: dest.uuid, vendedor_id: dest.owner_id, ciphertext: q.ciphertext });
    return moved;
}

/* ───────── bandeja de entrada (buzón de los sitios web) ───────── */

const inboxAad = (uuid) => `inbox:${uuid}`;

async function loadInbox() {
    S.inbox = [];
    const b = S.state?.bandeja;
    if (!b) return;
    const keys = new Map();
    for (const e of b.entradas) {
        try {
            const key = await C.openSealed(S.privateKey, e.llave);
            keys.set(e.uuid, key);
            S.inbox.push({ ...e, data: await C.decryptJson(key, e.ciphertext, inboxAad(e.uuid)) });
        } catch {
            S.inbox.push({ ...e, data: null });
        }
    }
    // supervisores nombrados después de que llegaron estas entradas: se sellan desde aquí
    const llaves = {};
    for (const p of b.pendientes) {
        const key = keys.get(p.uuid);
        if (!key) continue;
        (llaves[p.uuid] ??= {})[p.user_id] = await C.sealForPublicKey(p.public_key, key);
    }
    if (Object.keys(llaves).length) api(`${API}/buzon/sellar`, { body: { llaves } }).catch(() => {});
}

/** Ficha de la base Leads a partir de lo que escribió la persona en el formulario. */
export function inboxValues(e) {
    const d = e.data ?? {};
    return Object.fromEntries(Object.entries({
        nombre: d.nombre, empresa: d.institucion, cargo: d.cargo, correo: d.correo, celular: d.whatsapp,
        c_productos_interes: d.interes, comentarios: d.mensaje,
        c_origen_detalle: [e.sitio_nombre, d.formulario, d.pagina].filter(Boolean).join(' · '),
    }).filter(([, v]) => v));
}

function renderInbox() {
    const items = S.inbox ?? [];
    const pill = $('[data-inbox-pill]');
    pill.textContent = items.length;
    pill.hidden = !items.length;
    $('[data-inbox-table]').hidden = !items.length;
    $('[data-inbox-empty]').hidden = !!items.length;
    const targets = [...S.bases.values()].filter((b) => b.key && S.team.get(b.owner_id)?.active !== false);
    $('[data-inbox-rows]').replaceChildren(...items.map((e) => {
        const d = e.data;
        const tr = el('tr');
        const cell = (label, ...children) => {
            const td = el('td', {}, ...children);
            td.dataset.label = label;
            return td;
        };
        const sel = el('select', {}, new Option('Elegir…', ''), ...targets.map((b) => new Option(`${b.owner_name}${b.owner_id === cfg.user_id ? ' (tú)' : ''}`, b.uuid)));
        sel.setAttribute('aria-label', 'Asignar a');
        const assign = el('button', { type: 'button', className: 'btn small', textContent: 'Asignar' });
        const discard = el('button', { type: 'button', className: 'btn small secondary', textContent: 'Descartar' });
        assign.disabled = !d;
        assign.addEventListener('click', () => assignInbox(e, sel.value, assign));
        discard.addEventListener('click', () => discardInbox(e, discard));
        const canal = cfg.canales_contacto[e.contacto_canal] ?? '—';
        tr.append(
            cell('Recibido', el('span', { textContent: fmtDate(e.created_at) }), el('br'), el('span', { className: 'muted small', textContent: e.sitio_nombre })),
            cell('Persona', d ? el('strong', { textContent: d.nombre || '—' }) : el('em', { textContent: e.llave ? 'No se pudo descifrar' : 'Aún sin llave para ti: se comparte cuando otro supervisor abra Ventas' }),
                d ? el('br') : null, d ? el('span', { className: 'muted small', textContent: [d.institucion, d.cargo, cfg.paises[e.pais] ?? (d.pais_texto || (d.pais === 'XX' ? 'Otro país' : ''))].filter(Boolean).join(' · ') }) : null),
            cell('Contacto preferido', el('span', { textContent: canal }), el('br'), el('span', { className: 'muted small', textContent: d ? (e.contacto_canal === 'correo' ? d.correo : d.whatsapp) || '' : '' }), e.acuse_at ? el('br') : null, e.acuse_at ? el('span', { className: 'muted small', textContent: 'Acuse de recibo enviado' }) : null),
            cell('Mensaje', el('div', { className: 'msg', textContent: d ? [d.interes ? `Interés: ${d.interes}` : '', d.mensaje].filter(Boolean).join('\n') : '' })),
            cell('Asignar a', sel),
            cell('Acciones', el('div', { className: 'actions' }, assign, discard)),
        );
        return tr;
    }));
}

async function assignInbox(e, baseUuid, btn) {
    const base = S.bases.get(baseUuid);
    if (!base?.key) return toast('Elige a quién asignar el prospecto.');
    const values = inboxValues(e);
    const excl = excludedBy(values, S.state.exclusiones);
    if (excl && !window.confirm(`Esta persona pidió ${excl.tipo === 'oposicion' ? 'oponerse al tratamiento' : 'eliminar sus datos'} (solicitud ${excl.folio}). Por la Ley 21.719 no debería cargarse. ¿Asignar de todos modos?`)) return;
    btn.disabled = true;
    try {
        const ciphertext = await L.encryptRecord(base.key, base.uuid, e.uuid, values);
        const res = await api(`${API}/buzon/${e.uuid}/asignar`, { body: {
            base: base.uuid, ciphertext, pais: e.pais || null,
            ...(e.contacto_canal === 'correo' ? { saludo: { nombre: values.nombre ?? null, institucion: values.empresa ?? null } } : {}),
            proximo_seguimiento_at: V.followupIso(V.localDate(V.addDays(new Date(), 1))),
        } });
        S.leads.push({ ...V.mergeLead(res.lead, { uuid: e.uuid, values }), base: base.uuid, vendedor_id: base.owner_id });
        S.inbox = S.inbox.filter((x) => x !== e);
        renderInbox();
        toast(`Asignado a ${base.owner_name}${base.owner_id === cfg.user_id ? '' : ' (le llega un aviso por correo)'}.`);
    } catch (err) {
        toast(errMsg(err));
        btn.disabled = false;
    }
}

async function discardInbox(e, btn) {
    if (!window.confirm('¿Descartar este prospecto? Se borra sin dejar copia.')) return;
    btn.disabled = true;
    try {
        await api(`${API}/buzon/${e.uuid}`, { method: 'DELETE' });
        S.inbox = S.inbox.filter((x) => x !== e);
        renderInbox();
        toast('Prospecto descartado.');
    } catch (err) {
        toast(errMsg(err));
        btn.disabled = false;
    }
}

/* ───────── llave de la organización ───────── */

async function openOrganization() {
    const st = $('[data-org-status]');
    try {
        status(st.parentElement, 'Abriendo con la llave de la organización…');
        const res = await api(`${API}/organizacion`, { method: 'GET' });
        const orgPriv = await C.openPrivateKey(S.vaultKey, res.protected_private_key, 'org-private-key');
        const keys = new Map();
        for (const b of res.bases) {
            if (!b.org_key) continue;
            try {
                keys.set(b.uuid, await L.openSharedListKey(orgPriv, b.org_key));
            } catch {
                /* base sellada con otra llave */
            }
        }
        S.org = { bases: res.bases, keys };
        renderOrg();
        status(st.parentElement, 'Listo. Elige a quién pasar los prospectos de cada base.', 'ok');
    } catch (err) {
        status(st.parentElement, errMsg(err), 'error');
    }
}

function renderOrg() {
    const targets = S.org.bases.filter((b) => b.owner_active && S.org.keys.has(b.uuid));
    $('[data-org-table]').hidden = false;
    $('[data-org-rows]').replaceChildren(...S.org.bases.map((b) => {
        const tr = el('tr');
        const sel = el('select', {}, new Option('Elegir persona…', ''), ...targets.filter((t) => t.uuid !== b.uuid).map((t) => new Option(t.owner_name, t.uuid)));
        sel.setAttribute('aria-label', `Pasar los prospectos de ${b.owner_name} a`);
        const btn = el('button', { type: 'button', className: 'btn small', textContent: 'Pasar todos' });
        btn.disabled = !S.org.keys.has(b.uuid) || !b.record_count;
        btn.addEventListener('click', () => orgMoveAll(b, sel.value, btn));
        const cell = (c, label) => {
            const td = el('td', {}, c);
            td.dataset.label = label;
            return td;
        };
        tr.append(
            cell(el('span', {}, el('strong', { textContent: b.owner_name }), b.owner_active ? null : el('span', { className: 'badge', textContent: 'suspendida' })), 'Base Leads de'),
            cell(S.org.keys.has(b.uuid) ? plural(b.record_count, 'prospecto', 'prospectos') : 'Sin sello de la organización', 'Prospectos'),
            cell(sel, 'Pasar todos a'),
            cell(btn, 'Acción'),
        );
        return tr;
    }));
}

async function orgMoveAll(src, destUuid, btn) {
    const dest = S.org.bases.find((b) => b.uuid === destUuid);
    if (!dest) return toast('Elige a quién pasar los prospectos.');
    if (!window.confirm(`¿Pasar los ${plural(src.record_count, 'prospecto', 'prospectos')} de ${src.owner_name} a ${dest.owner_name}? Queda registrado en Auditoría y se avisa por correo a ambos y a los supervisores.`)) return;
    try {
        btn.disabled = true;
        const res = await api(`${API}/organizacion/${src.uuid}/registros`, { method: 'GET' });
        const leads = res.records.map((r) => ({ uuid: r.uuid, base: src.uuid, ciphertext: r.ciphertext, values: null }));
        const quotes = (res.cotizaciones ?? []).map((q) => ({ ...q, base: src.uuid }));
        const moved = await reassign(leads, dest, 'organizacion', (uuid) => S.org.keys.get(uuid), quotes);
        dest.record_count += moved;
        src.record_count -= moved;
        renderOrg();
        toast(`${plural(moved, 'prospecto pasó', 'prospectos pasaron')} a ${dest.owner_name}.`);
        await load();
    } catch (err) {
        toast(errMsg(err));
        btn.disabled = false;
    }
}

$('[data-action="org-open"]').addEventListener('click', openOrganization);

/* ───────── cotizaciones, catálogo y reportes (ventas-cotizaciones.js) ───────── */

const QT = setupQuotes({
    S, cfg, $, $$, el, api, toast, status, field, isSupervisor, nameOf, errMsg, renderAll,
    download: (...args) => download(...args),
    currentLead: () => S.editing?.lead ?? null,
    adopt: (lead) => saveMeta(lead, {}),
    updateLead: (payload) => {
        const lead = S.leads.find((l) => l.uuid === payload.uuid);
        if (lead) Object.assign(lead, payload, { pending: false });
        renderAll();
    },
});

const FU = setupFollowups({ S, cfg, $, $$, el, api, toast, status, field, busy, isSupervisor, nameOf, errMsg });

/* ───────── avisos por correo ───────── */

const alertsPanel = $('[data-panel="alerts"]');
const alertsForm = $('[data-alerts-form]');
const alertsBtn = document.querySelector('[data-action="alerts"]');

function openAlerts() {
    const a = S.state?.avisos ?? { resumen: true, inmediatos: true };
    field(alertsForm, 'resumen').checked = !!a.resumen;
    field(alertsForm, 'inmediatos').checked = !!a.inmediatos;
    $$('[data-sup-only]', alertsForm).forEach((x) => (x.hidden = !isSupervisor()));
    status(alertsForm, '');
    returnFocus = document.activeElement;
    alertsPanel.hidden = false;
    field(alertsForm, 'resumen').focus();
}
function closeAlerts() {
    alertsPanel.hidden = true;
    if (returnFocus?.isConnected) returnFocus.focus();
    returnFocus = null;
}
alertsBtn?.addEventListener('click', openAlerts);
$$('[data-action="close-alerts"]').forEach((b) => b.addEventListener('click', closeAlerts));
alertsForm.addEventListener('submit', async (e) => {
    e.preventDefault();
    try {
        await busy(alertsForm, 'Guardando…', async () => {
            const res = await api(`${API}/preferencias`, { method: 'PUT', body: { resumen: field(alertsForm, 'resumen').checked, inmediatos: field(alertsForm, 'inmediatos').checked } });
            S.state.avisos = res.avisos;
        });
        closeAlerts();
        toast('Avisos por correo guardados.');
    } catch (err) {
        status(alertsForm, errMsg(err), 'error');
    }
});

/* ───────── navegación ───────── */

function route() {
    const hash = location.hash.replace('#', '');
    const org = hash === 'organizacion' && cfg.custodio;
    const inbox = hash === 'bandeja' && isSupervisor();
    const quotes = hash === 'cotizaciones' || hash.startsWith('c-');
    const reports = hash === 'reportes';
    const catalog = hash === 'catalogo' && isSupervisor();
    const followups = hash === 'seguimientos';
    S.view = hash === 'lista' ? 'table' : 'board';
    const active = org ? 'org' : inbox ? 'inbox' : quotes ? 'quotes' : reports ? 'reports' : catalog ? 'catalog' : followups ? 'followups' : S.view;
    $$('[data-tab-link]').forEach((a) => a.classList.toggle('active', a.dataset.tabLink === active));
    const other = org || inbox || quotes || reports || catalog || followups;
    $('[data-view="pipeline"]').hidden = other;
    $('[data-view="org"]').hidden = !org;
    $('[data-view="inbox"]').hidden = !inbox;
    $('[data-view="quotes"]').hidden = !quotes;
    $('[data-view="reports"]').hidden = !reports;
    $('[data-view="catalog"]').hidden = !catalog;
    $('[data-view="followups"]').hidden = !followups;
    if (inbox) renderInbox();
    else if (quotes) QT.renderList();
    else if (reports) QT.loadReport();
    else if (catalog) QT.renderCatalog();
    else if (followups) FU.render();
    else if (!org) renderAll();
    if (hash.startsWith('p-')) {
        const lead = S.leads.find((l) => l.uuid === hash.slice(2));
        if (lead) openLead(lead);
    }
    if (hash.startsWith('c-')) {
        const q = QT.quoteByUuid(hash.slice(2));
        if (q) QT.openQuote(q);
    }
}
window.addEventListener('hashchange', route);
$$('[data-filter]').forEach((i) => i.addEventListener(i.tagName === 'INPUT' ? 'input' : 'change', renderAll));
$$('[data-action="new-lead"]').forEach((b) => b.addEventListener('click', () => openLead(null)));
root.querySelectorAll('[data-action="close"]').forEach((b) => b.addEventListener('click', closeLead));
document.addEventListener('keydown', (e) => {
    if (e.key === 'Escape' && !leadPanel.hidden) closeLead();
    if (e.key === 'Escape' && !alertsPanel.hidden) closeAlerts();
});

function setupStatic() {
    options(field(leadForm, 'etapa'), Object.entries(ETAPAS).map(([k, e]) => [k, e.nombre]), false);
    options(field(leadForm, 'temperatura'), Object.entries(cfg.temperaturas));
    options(field(leadForm, 'motivo_perdida'), Object.entries(cfg.motivos_perdida));
    options(field(leadForm, 'moneda'), cfg.monedas.map((m) => [m, m]), false);
    options(field(leadForm, 'pais'), Object.entries(cfg.paises));
    options(field(leadForm, 'origen'), Object.entries(cfg.origenes), false);
    options(field(leadForm, 'contacto_canal'), Object.entries(cfg.canales_contacto));
    options($('[data-filter="temperatura"]'), Object.entries(cfg.temperaturas));
    options($('[data-filter="origen"]'), Object.entries(cfg.origenes));
    $('[data-tab-link="org"]').hidden = !cfg.custodio;
}

function setupTeam() {
    $('[data-vendor-filter]').hidden = !isSupervisor();
    $('[data-tab-link="inbox"]').hidden = !isSupervisor();
    $('[data-tab-link="catalog"]').hidden = !isSupervisor();
    QT.setupFilters();
    QT.setupReports();
    if (isSupervisor()) renderInbox();
    options($('[data-filter="vendedor"]'), [...S.bases.values()].map((b) => [String(b.owner_id), b.owner_name]));
}

/* ───────── bloqueo ───────── */

async function fetchKeys() {
    S.keys ??= await api(cfg.keys_url, { method: 'GET' });
    return S.keys;
}

function showLocked() {
    stopAutoLock();
    if (!leadPanel.hidden) closeLead();
    QT.reset();
    Object.assign(S, { vaultKey: null, privateKey: null, bases: new Map(), leads: [], inbox: [], org: null, calendar: undefined });
    $('[data-inbox-rows]').replaceChildren();
    $('[data-board]').replaceChildren();
    $('[data-rows]').replaceChildren();
    $('[data-org-rows]').replaceChildren();
    unlockedView.hidden = true;
    lockedForm.hidden = false;
    lockBtn.hidden = true;
    if (alertsBtn) alertsBtn.hidden = true;
    if (!alertsPanel.hidden) closeAlerts();
    field(lockedForm, 'password').focus();
}

async function showUnlocked() {
    lockedForm.hidden = true;
    unlockedView.hidden = false;
    lockBtn.hidden = false;
    stopAutoLock = startAutoLock(cfg.auto_lock_minutes, showLocked);
    try {
        await load();
    } catch (err) {
        const note = $('[data-setup-note]');
        note.textContent = `No se pudo abrir Ventas: ${errMsg(err)}`;
        note.hidden = false;
    }
    setupTeam();
    if (alertsBtn) alertsBtn.hidden = !S.state;
    route();
}

lockedForm.addEventListener('submit', async (e) => {
    e.preventDefault();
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

function download(bytesOrText, filename, type) {
    const blob = new Blob([bytesOrText], { type });
    const a = el('a', { href: URL.createObjectURL(blob), download: filename });
    document.body.append(a);
    a.click();
    a.remove();
    setTimeout(() => URL.revokeObjectURL(a.href), 2000);
}

setupStatic();
(async () => {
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
