import * as C from '../crypto/vault-crypto.js';
import * as L from '../crypto/lists-crypto.js';
import { api } from '../lib/http.js';
import { clearVaultKey, loadVaultKey, startAutoLock, storeVaultKey } from '../lib/session-keys.js';
import { busy, companyName, readConfig, status } from '../lib/ui.js';
import { COMMENTS_FIELD, CUSTOM_TYPES, DEFAULT_VISIBLE, LEGAL_BASES, STANDARD_FIELDS, guessField, isEmail, isPhone, listFields, newFieldKey } from '../data/fields.js';
import { looksLikeHeader, parseTable, toDelimited } from '../data/csv.js';
import { formatRut, isValidRut, cleanRut } from '../data/rut.js';
import { buildPdf } from '../data/pdf.js';
import { buildDocPdf } from '../data/certificado.js';
import { criteriaFrom, excludedBy, kindLabel, matchRecord } from '../data/personas.js';
import { incorporarAcademia, resumenAcademia } from '../data/academia.js';

/*
 * Bases de datos internas. Todo se descifra y cifra en este navegador:
 * el servidor solo guarda sobres cifrados (ni el nombre de la lista ni sus columnas son visibles para él).
 * Los datos se insertan siempre con textContent / new Option (nunca innerHTML).
 */

const root = document.getElementById('listas');
const cfg = readConfig(root);
const $ = (sel, el = root) => el.querySelector(sel);
const $$ = (sel, el = root) => [...el.querySelectorAll(sel)];
const field = (form, name) => form.elements.namedItem(name);
const el = (tag, props = {}, ...children) => {
    const n = Object.assign(document.createElement(tag), props);
    for (const c of children) if (c !== null && c !== undefined) n.append(c);
    return n;
};

const API = '/api/listas';
const PAGE = 200;
const S = {
    vaultKey: null, privateKey: null, keys: null,
    lists: [], recipients: null,
    current: null, records: [], selected: new Set(), shown: PAGE,
    importRows: null, editingRecord: null, editingList: null,
};
const lockedForm = $('[data-state="locked"]');
const unlockedView = $('[data-state="unlocked"]');
const lockBtn = document.querySelector('[data-action="lock"]');
const panels = $$('.overlay');
let stopAutoLock = () => {};
let toastTimer;
let returnFocus = null;

/* ───────── utilidades ───────── */

function toast(message) {
    const t = $('[data-toast]');
    t.textContent = message;
    t.hidden = false;
    clearTimeout(toastTimer);
    toastTimer = setTimeout(() => (t.hidden = true), 4500);
}

const fmtDate = (iso) => {
    if (!iso) return '—';
    try {
        return new Date(iso).toLocaleDateString('es-CL', { day: '2-digit', month: 'short', year: 'numeric' });
    } catch {
        return iso;
    }
};
const labeled = (text, label) => {
    const td = el('td', { textContent: text });
    td.dataset.label = label;
    return td;
};
const plural = (n, one, many) => `${n.toLocaleString('es-CL')} ${n === 1 ? one : many}`;
const canEdit = (list) => list && (list.permission === 'owner' || list.permission === 'edit');
const today = () => new Date().toISOString().slice(0, 10);

function openPanel(name) {
    returnFocus = document.activeElement;
    panels.forEach((p) => (p.hidden = p.dataset.panel !== name));
    const p = $(`[data-panel="${name}"]`);
    status(p, '');
    p.querySelector('input:not([type=hidden]):not([type=checkbox]):not([type=radio]), select, textarea, button')?.focus();
    return p;
}

function closePanels() {
    panels.forEach((p) => (p.hidden = true));
    $('[data-record-fields]').replaceChildren(); // no dejar datos descifrados en el DOM
    S.editingRecord = S.importRows = null;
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

const slug = (s) => String(s || 'base-de-datos').toLowerCase().normalize('NFD').replace(/[̀-ͯ]/g, '').replace(/[^a-z0-9]+/g, '-').replace(/^-|-$/g, '').slice(0, 60) || 'base-de-datos';

/* ───────── listas ───────── */

async function decryptList(raw) {
    const list = { ...raw, meta: null, key: null, error: false };
    try {
        list.key = raw.permission === 'owner'
            ? await L.openOwnListKey(S.vaultKey, S.privateKey, raw.uuid, raw.owner_key)
            : await L.openSharedListKey(S.privateKey, raw.sealed_key);
        list.meta = await L.decryptMeta(list.key, raw.uuid, raw.meta_ciphertext);
    } catch {
        list.error = true;
    }
    return list;
}

async function loadLists() {
    const res = await api(API, { method: 'GET' });
    S.lists = await Promise.all(res.lists.map(decryptList));
    renderLists();
    // Bases recibidas por transferencia: se re-envuelve la llave con la bóveda propia
    for (const l of S.lists.filter((x) => x.permission === 'owner' && !x.error && !C.isWrappedOwnerKey(x.owner_key))) {
        try {
            const owner_key = await L.wrapOwnListKey(S.vaultKey, l.uuid, l.key);
            await api(`${API}/${l.uuid}/llave`, { method: 'PUT', body: { owner_key } });
            l.owner_key = owner_key;
        } catch {
            /* se reintenta la próxima vez */
        }
    }
}

function accessText(l) {
    if (l.permission === 'owner') return l.shares?.length ? `Tuya · compartida con ${l.shares.length}` : 'Tuya';
    return `De ${l.owner_name} · ${l.permission === 'edit' ? 'puedes editar' : 'solo lectura'}`;
}

function renderLists() {
    const q = $('[data-lists-search]').value.trim().toLowerCase();
    const rows = S.lists
        .filter((l) => !q || (l.meta && `${l.meta.nombre} ${l.meta.descripcion || ''}`.toLowerCase().includes(q)))
        .sort((a, b) => (a.meta?.nombre || '').localeCompare(b.meta?.nombre || '', 'es', { sensitivity: 'base' }))
        .map((l) => {
            const tr = el('tr', { className: 'item list-row' });
            tr.dataset.uuid = l.uuid;
            const name = el('button', { type: 'button', className: 'prod-name', textContent: l.error ? 'No se pudo descifrar esta base de datos' : l.meta.nombre });
            name.dataset.open = l.uuid;
            const body = el('div', { className: 'prod-body' }, name);
            if (l.meta?.descripcion) body.append(el('span', { className: 'clamp small', textContent: l.meta.descripcion }));
            const mark = el('span', { className: 'prod-mark', textContent: (l.meta?.nombre?.trim()[0] || '?').toUpperCase() });
            mark.setAttribute('aria-hidden', 'true');
            tr.append(
                el('td', { className: 'c-prod' }, el('div', { className: 'prod' }, mark, body)),
                labeled(l.record_count.toLocaleString('es-CL'), 'Registros'),
                labeled(accessText(l), 'Acceso'),
                labeled(fmtDate(l.updated_at), 'Actualizada'),
            );
            if (l.permission !== 'owner') tr.classList.add('shared');
            return tr;
        });
    $('[data-lists]').replaceChildren(...rows);
    const total = S.lists.length;
    $('[data-lists-count]').textContent = total ? `${plural(total, 'base de datos', 'bases de datos')}${q ? ` · ${rows.length} coinciden` : ''}` : '';
    $('[data-lists-empty]').hidden = total > 0;
    $('[data-lists-table]').hidden = total === 0;
    const raw = $('[data-lists-search]').value.trim();
    $('[data-search-content-row]').hidden = raw.length < 3;
    $('[data-search-content-label]').textContent = `Buscar «${raw}» dentro de los registros de todas mis bases`;
}

$('[data-lists]').addEventListener('click', (e) => {
    const target = e.target.closest('[data-uuid]');
    if (target) window.location.hash = `#lista/${target.dataset.uuid}`;
});
$('[data-lists-search]').addEventListener('input', renderLists);

/* ───────── navegación ───────── */

async function route() {
    const m = window.location.hash.match(/^#lista\/([0-9a-f-]{36})$/i);
    closePanels();
    if (!m) {
        S.current = null;
        S.records = [];
        S.selected.clear();
        $('[data-records]').replaceChildren();
        showTab(window.location.hash === '#buscar' ? 'people' : window.location.hash === '#solicitudes' ? 'requests' : 'lists');
        return;
    }
    const list = S.lists.find((l) => l.uuid === m[1]);
    if (!list || list.error) {
        window.location.hash = '';
        return toast('No tienes acceso a esa base de datos.');
    }
    await openList(list);
}

window.addEventListener('hashchange', () => {
    if (S.ready) route();
});
$('[data-action="back"]').addEventListener('click', (e) => {
    e.preventDefault();
    window.location.hash = '';
});

/* ───────── una lista ───────── */

function showTab(tab) {
    $('[data-view="list"]').hidden = true;
    $('[data-list-tabs]').hidden = false;
    for (const v of ['lists', 'people', 'requests']) $(`[data-view="${v}"]`).hidden = v !== tab;
    $$('[data-tab-link]').forEach((a) => {
        a.classList.toggle('active', a.dataset.tabLink === tab);
        if (a.dataset.tabLink === tab) a.setAttribute('aria-current', 'page');
        else a.removeAttribute('aria-current');
    });
    if (tab === 'lists') renderLists();
    if (tab === 'requests') renderRequests();
    if (tab === 'people') renderPeople();
}

async function openList(list) {
    $('[data-list-tabs]').hidden = true;
    for (const v of ['people', 'requests']) $(`[data-view="${v}"]`).hidden = true;
    S.current = list;
    S.records = [];
    S.selected.clear();
    S.shown = PAGE;
    $('[data-records-search]').value = '';
    $('[data-view="lists"]').hidden = true;
    $('[data-view="list"]').hidden = false;
    renderListHead();
    $('[data-records-count]').textContent = `Descifrando ${plural(list.record_count, 'registro', 'registros')}…`;
    $('[data-records]').replaceChildren();
    await loadRecords();
}

async function loadRecords() {
    const list = S.current;
    const res = await api(`${API}/${list.uuid}/registros`, { method: 'GET' });
    const out = [];
    for (const r of res.records) {
        try {
            out.push({ uuid: r.uuid, values: await L.decryptRecord(list.key, list.uuid, r.uuid, r.ciphertext), updated_at: r.updated_at });
        } catch {
            out.push({ uuid: r.uuid, values: {}, error: true });
        }
    }
    if (S.current !== list) return; // se cambió de lista mientras descifraba
    S.records = out;
    list.record_count = out.length;
    renderRecords();
}

function renderListHead() {
    const l = S.current;
    const m = l.meta;
    $('[data-list-name]').textContent = m.nombre;
    const badge = $('[data-list-badge]');
    badge.textContent = accessText(l);
    badge.hidden = false;
    $('[data-list-desc]').textContent = m.descripcion || '';
    $('[data-list-desc]').hidden = !m.descripcion;

    const legal = [['Origen', m.origen], ['Finalidad', m.finalidad], ['Base de licitud', m.base_licitud], ['Conservar hasta', m.conservar_hasta ? fmtDate(`${m.conservar_hasta}T12:00:00`) : '']]
        .filter(([, v]) => v);
    $('[data-list-legal]').replaceChildren(...legal.flatMap(([k, v]) => [el('dt', { textContent: k }), el('dd', { textContent: v })]));
    $('[data-list-legal]').hidden = legal.length === 0;
    const warn = $('[data-retention-warning]');
    warn.hidden = !(m.conservar_hasta && m.conservar_hasta < today());
    warn.textContent = warn.hidden ? '' : `El plazo de conservación venció el ${fmtDate(`${m.conservar_hasta}T12:00:00`)}. Revisa si aún necesitas estos datos; si no, elimínalos o actualiza el plazo en "Campos y datos".`;

    $$('[data-needs]').forEach((b) => {
        b.hidden = b.dataset.needs === 'owner' ? l.permission !== 'owner' : !canEdit(l);
    });
}

const searchText = (r) => Object.values(r.values).join(' ').toLowerCase();

function filteredRecords() {
    const q = $('[data-records-search]').value.trim().toLowerCase();
    return q ? S.records.filter((r) => searchText(r).includes(q)) : S.records;
}

function cellText(f, v) {
    if (v === undefined || v === null || v === '') return '';
    if (f.type === 'bool') return v === true || v === 'Sí' ? 'Sí' : 'No';
    if (f.type === 'date') return /^\d{4}-\d{2}-\d{2}$/.test(v) ? v.split('-').reverse().join('-') : String(v);
    return String(v);
}

function renderRecords() {
    const fields = listFields(S.current.meta);
    const list = filteredRecords();
    const head = el('th', { className: 'c-check' });
    const all = el('input', { type: 'checkbox', title: 'Seleccionar todos los resultados' });
    all.checked = list.length > 0 && list.every((r) => S.selected.has(r.uuid));
    all.dataset.selectAll = '1';
    head.append(all);
    $('[data-records-head]').replaceChildren(head, ...fields.map((f) => el('th', { scope: 'col', textContent: f.label })));

    const rows = list.slice(0, S.shown).map((r) => {
        const tr = el('tr');
        tr.dataset.uuid = r.uuid;
        const cb = el('input', { type: 'checkbox', checked: S.selected.has(r.uuid) });
        cb.setAttribute('aria-label', 'Seleccionar registro');
        tr.append(el('td', { className: 'c-check' }, cb));
        if (r.error) {
            tr.classList.add('broken');
            tr.append(el('td', { colSpan: fields.length, textContent: 'No se pudo descifrar este registro' }));
            return tr;
        }
        for (const f of fields) {
            const td = el('td', { textContent: cellText(f, r.values[f.key]) });
            td.dataset.label = f.label;
            if (f.key === 'comentarios') td.className = 'c-comment';
            tr.append(td);
        }
        return tr;
    });
    $('[data-records]').replaceChildren(...rows);
    $('[data-action="more-records"]').hidden = list.length <= S.shown;

    const q = $('[data-records-search]').value.trim();
    $('[data-records-count]').textContent = S.records.length
        ? `${plural(S.records.length, 'registro', 'registros')}${q ? ` · ${list.length.toLocaleString('es-CL')} coinciden` : ''}${list.length > S.shown ? ` · mostrando ${S.shown.toLocaleString('es-CL')}` : ''}`
        : '';
    $('[data-records-empty]').hidden = S.records.length > 0;
    $('[data-records-table]').hidden = S.records.length === 0;
    renderBulk();
}

function renderBulk() {
    const n = S.selected.size;
    $('[data-bulk]').hidden = n === 0;
    $('[data-bulk-count]').textContent = n ? `${plural(n, 'seleccionado', 'seleccionados')}` : '';
}

$('[data-records-search]').addEventListener('input', () => {
    S.shown = PAGE;
    renderRecords();
});
$('[data-action="more-records"]').addEventListener('click', () => {
    S.shown += PAGE;
    renderRecords();
});

$('[data-records-table]').addEventListener('change', (e) => {
    if (e.target.dataset.selectAll) {
        const ids = filteredRecords().map((r) => r.uuid);
        if (e.target.checked) ids.forEach((id) => S.selected.add(id));
        else ids.forEach((id) => S.selected.delete(id));
        return renderRecords();
    }
    const tr = e.target.closest('tr[data-uuid]');
    if (tr && e.target.type === 'checkbox') {
        if (e.target.checked) S.selected.add(tr.dataset.uuid);
        else S.selected.delete(tr.dataset.uuid);
        renderBulk();
    }
});

$('[data-records]').addEventListener('click', (e) => {
    if (e.target.closest('input')) return;
    const tr = e.target.closest('tr[data-uuid]');
    const r = tr && S.records.find((x) => x.uuid === tr.dataset.uuid);
    if (r && !r.error) openRecord(r);
});

$('[data-action="bulk-clear"]').addEventListener('click', () => {
    S.selected.clear();
    renderRecords();
});

/* ───────── ficha de la lista (datos y campos) ───────── */

const listForm = $('[data-list-form]');
field(listForm, 'base_licitud').replaceChildren(new Option('Sin especificar', ''), ...LEGAL_BASES.map((b) => new Option(b, b)));

function customFieldRow(def = { key: '', label: '', type: 'text', options: [] }) {
    const row = el('div', { className: 'custom-row' });
    row.dataset.key = def.key;
    const label = el('input', { type: 'text', value: def.label, placeholder: 'Nombre del campo', maxLength: 60 });
    label.dataset.cf = 'label';
    label.setAttribute('aria-label', 'Nombre del campo');
    const type = el('select');
    type.dataset.cf = 'type';
    type.setAttribute('aria-label', 'Tipo de campo');
    type.append(...Object.entries(CUSTOM_TYPES).map(([k, v]) => new Option(v, k, false, k === def.type)));
    const options = el('input', { type: 'text', value: (def.options || []).join(', '), placeholder: 'Opciones separadas por coma' });
    options.dataset.cf = 'options';
    options.setAttribute('aria-label', 'Opciones');
    options.hidden = def.type !== 'select';
    type.addEventListener('change', () => (options.hidden = type.value !== 'select'));
    const remove = el('button', { type: 'button', className: 'icon-btn danger', title: 'Quitar campo' });
    remove.append(svgIcon('#i-trash'), el('span', { className: 'sr', textContent: 'Quitar campo' }));
    remove.addEventListener('click', () => {
        if (def.key && S.records.some((r) => r.values[def.key])) {
            if (!window.confirm('Este campo tiene datos. Si lo quitas dejará de mostrarse y exportarse (los datos se conservan cifrados por si lo vuelves a crear con el mismo nombre). ¿Continuar?')) return;
        }
        row.remove();
    });
    row.append(label, type, options, remove);
    return row;
}

function svgIcon(href) {
    const ns = 'http://www.w3.org/2000/svg';
    const svg = document.createElementNS(ns, 'svg');
    svg.setAttribute('class', 'i');
    const use = document.createElementNS(ns, 'use');
    use.setAttribute('href', href);
    svg.append(use);
    return svg;
}

function openListEditor(list = null) {
    S.editingList = list;
    const m = list?.meta ?? { campos_estandar: DEFAULT_VISIBLE, campos: [] };
    listForm.reset();
    $('[data-list-editor-title]').textContent = list ? `Campos y datos de «${m.nombre}»` : 'Nueva base de datos';
    for (const k of ['nombre', 'descripcion', 'origen', 'finalidad', 'base_licitud', 'conservar_hasta']) field(listForm, k).value = m[k] || '';
    const visible = new Set(m.campos_estandar ?? DEFAULT_VISIBLE);
    const groups = {};
    for (const f of STANDARD_FIELDS) (groups[f.group] ??= []).push(f);
    $('[data-std-fields]').replaceChildren(...Object.entries(groups).map(([g, fs]) => el('fieldset', { className: 'std-group' },
        el('legend', { textContent: g }),
        ...fs.map((f) => {
            const cb = el('input', { type: 'checkbox', checked: visible.has(f.key) });
            cb.dataset.std = f.key;
            return el('label', { className: 'check' }, cb, el('span', { textContent: f.label }));
        }),
    )));
    $('[data-custom-fields]').replaceChildren(...(m.campos || []).map(customFieldRow));
    openPanel('list-editor');
    field(listForm, 'nombre').focus();
}

$$('[data-action="new-list"]').forEach((b) => b.addEventListener('click', () => openListEditor()));
$('[data-action="edit-list"]').addEventListener('click', () => openListEditor(S.current));
$('[data-action="add-field"]').addEventListener('click', () => {
    const row = customFieldRow();
    $('[data-custom-fields]').append(row);
    row.querySelector('input').focus();
});

function readListForm(prev) {
    const nombre = field(listForm, 'nombre').value.trim();
    if (!nombre) throw new Error('Escribe un nombre para la base de datos.');
    const used = [];
    const campos = [];
    for (const row of $$('.custom-row', listForm)) {
        const label = row.querySelector('[data-cf="label"]').value.trim();
        if (!label) continue;
        const type = row.querySelector('[data-cf="type"]').value;
        const options = type === 'select' ? row.querySelector('[data-cf="options"]').value.split(',').map((s) => s.trim()).filter(Boolean) : [];
        // conserva la clave existente; si un campo quitado vuelve con el mismo nombre, recupera su clave
        const key = row.dataset.key || (prev?.campos_ocultos || []).find((c) => c.label.toLowerCase() === label.toLowerCase())?.key
            || newFieldKey(label, [...used, ...STANDARD_FIELDS.map((f) => f.key), ...(prev?.campos || []).map((c) => c.key)]);
        used.push(key);
        campos.push({ key, label, type, options });
    }
    const removed = (prev?.campos || []).filter((c) => !used.includes(c.key));
    const hidden = [...(prev?.campos_ocultos || []).filter((c) => !used.includes(c.key)), ...removed];
    return {
        nombre,
        descripcion: field(listForm, 'descripcion').value.trim(),
        origen: field(listForm, 'origen').value.trim(),
        finalidad: field(listForm, 'finalidad').value.trim(),
        base_licitud: field(listForm, 'base_licitud').value,
        conservar_hasta: field(listForm, 'conservar_hasta').value,
        campos_estandar: $$('[data-std]', listForm).filter((c) => c.checked).map((c) => c.dataset.std),
        campos,
        campos_ocultos: hidden,
    };
}

async function saveMeta(list, meta) {
    const meta_ciphertext = await L.encryptMeta(list.key, list.uuid, meta);
    const res = await api(`${API}/${list.uuid}`, { method: 'PUT', body: { meta_ciphertext, revision: list.revision } });
    list.revision = res.revision;
    list.meta = meta;
}

listForm.addEventListener('submit', async (e) => {
    e.preventDefault();
    const list = S.editingList;
    try {
        const meta = readListForm(list?.meta);
        await busy(listForm, 'Cifrando…', async () => {
            if (!list) {
                const uuid = crypto.randomUUID();
                const { payload } = await L.createList(S.vaultKey, uuid, meta);
                await api(API, { body: payload });
                await loadLists();
                closePanels();
                window.location.hash = `#lista/${uuid}`;
                toast('Base de datos creada.');
            } else {
                await saveMeta(list, meta);
                closePanels();
                renderListHead();
                renderRecords();
                toast('Cambios guardados.');
            }
        });
    } catch (err) {
        if (err.data?.conflict) {
            closePanels();
            await reloadCurrent();
            return toast(err.message);
        }
        status($('[data-panel="list-editor"]'), err.message, 'error');
    }
});

async function reloadCurrent() {
    const uuid = S.current?.uuid;
    await loadLists();
    const list = S.lists.find((l) => l.uuid === uuid);
    if (list) await openList(list);
    else window.location.hash = '';
}

$('[data-action="delete-list"]').addEventListener('click', async () => {
    const l = S.current;
    const extra = l.shares?.length ? ` También dejará de estar disponible para ${plural(l.shares.length, 'persona', 'personas')}.` : '';
    if (!window.confirm(`¿Eliminar «${l.meta.nombre}» y sus ${plural(S.records.length, 'registro', 'registros')}? No se puede deshacer.${extra}`)) return;
    try {
        await api(`${API}/${l.uuid}`, { method: 'DELETE' });
        S.lists = S.lists.filter((x) => x.uuid !== l.uuid);
        window.location.hash = '';
        toast('Base de datos eliminada.');
    } catch (err) {
        toast(err.message);
    }
});

/* ───────── registro ───────── */

const recordForm = $('[data-record-form]');

function inputFor(f, value, readOnly) {
    let input;
    if (f.type === 'textarea') input = el('textarea', { rows: 6, maxLength: 10000, value: value || '' });
    else if (f.type === 'select' || f.type === 'bool') {
        input = el('select');
        const opts = f.type === 'bool' ? ['Sí', 'No'] : f.options || [];
        input.append(new Option('—', ''), ...opts.map((o) => new Option(o, o)));
        if (value && !opts.includes(value)) input.append(new Option(value, value));
        input.value = value === true ? 'Sí' : value === false ? 'No' : value || '';
    } else {
        const type = { email: 'email', tel: 'tel', url: 'url', date: 'date', number: 'number' }[f.type] || 'text';
        input = el('input', { type, value: value ?? '', maxLength: 500 });
        if (f.type === 'rut') input.addEventListener('blur', () => isValidRut(input.value) && (input.value = formatRut(input.value)));
        if (f.type === 'tel') input.inputMode = 'tel';
        if (f.type === 'email') input.autocomplete = 'off';
    }
    input.name = f.key;
    input.disabled = readOnly;
    return input;
}

function openRecord(record = null) {
    const list = S.current;
    const readOnly = !canEdit(list);
    S.editingRecord = record;
    const fields = listFields(list.meta);
    const values = record?.values ?? {};
    const groups = fields.map((f) => {
        const wrap = el('label', { className: `field${f.key === 'comentarios' ? ' full' : ''}` }, el('span', { textContent: f.label }), inputFor(f, values[f.key], readOnly));
        return wrap;
    });
    $('[data-record-fields]').replaceChildren(...groups);
    $('[data-record-title]').textContent = record ? (readOnly ? 'Registro (solo lectura)' : 'Editar registro') : 'Nuevo registro';
    $('[data-action="delete-record"]').hidden = !record || readOnly;
    $$('button[type=submit]', recordForm).forEach((b) => (b.hidden = readOnly));
    recordForm.querySelector('[data-and-new]').hidden = readOnly || !!record;
    openPanel('record-editor');
}

$('[data-action="new-record"]').addEventListener('click', () => openRecord());

function collectRecord() {
    const fields = listFields(S.current.meta);
    const values = { ...(S.editingRecord?.values ?? {}) };
    const problems = [];
    for (const f of fields) {
        const input = recordForm.elements.namedItem(f.key);
        if (!input) continue;
        let v = input.value.trim();
        if (f.type === 'email' && v && !isEmail(v)) problems.push(`${f.label}: el correo no es válido.`);
        if (f.type === 'rut' && v) {
            if (!isValidRut(v)) problems.push(`${f.label}: el RUT no es válido (revisa el dígito verificador).`);
            else v = formatRut(v);
        }
        if (f.type === 'tel' && v && !isPhone(v)) problems.push(`${f.label}: usa solo números, espacios, + o guiones.`);
        if (v === '') delete values[f.key];
        else values[f.key] = v;
    }
    return { values, problems };
}

recordForm.addEventListener('submit', async (e) => {
    e.preventDefault();
    const andNew = e.submitter?.hasAttribute('data-and-new');
    const { values, problems } = collectRecord();
    const panel = $('[data-panel="record-editor"]');
    if (problems.length) return status(panel, problems.join(' '), 'error');
    if (!Object.keys(values).length) return status(panel, 'Completa al menos un campo.', 'error');
    const list = S.current;
    const existing = S.editingRecord;
    const excl = !existing && excludedBy(values, S.dr?.exclusiones);
    if (excl && !window.confirm(`Esta persona pidió ${excl.tipo === 'oposicion' ? 'oponerse al tratamiento' : 'eliminar sus datos'} (solicitud ${excl.folio}). Por la Ley 21.719 no debería volver a cargarse. ¿Guardar de todos modos?`)) return;
    const uuid = existing?.uuid ?? crypto.randomUUID();
    try {
        await busy(recordForm, 'Guardando…', async () => {
            const ciphertext = await L.encryptRecord(list.key, list.uuid, uuid, values);
            await api(`${API}/${list.uuid}/registros`, { body: { records: [{ uuid, ciphertext }], origen: existing ? 'edicion' : 'formulario' } });
        });
        if (existing) existing.values = values;
        else S.records.push({ uuid, values, updated_at: new Date().toISOString() });
        list.record_count = S.records.length;
        renderRecords();
        if (andNew) {
            openRecord();
            status(panel, 'Registro guardado. Puedes agregar el siguiente.', 'ok');
        } else {
            closePanels();
            toast(existing ? 'Registro actualizado.' : 'Registro agregado.');
        }
    } catch (err) {
        status(panel, err.message, 'error');
    }
});

async function deleteRecords(uuids) {
    const list = S.current;
    const res = await api(`${API}/${list.uuid}/registros/eliminar`, { body: { uuids } });
    const gone = new Set(uuids);
    S.records = S.records.filter((r) => !gone.has(r.uuid));
    uuids.forEach((u) => S.selected.delete(u));
    list.record_count = S.records.length;
    renderRecords();
    return res.deleted;
}

$('[data-action="delete-record"]').addEventListener('click', async () => {
    const r = S.editingRecord;
    if (!r || !window.confirm('¿Eliminar este registro? No se puede deshacer.')) return;
    try {
        await deleteRecords([r.uuid]);
        closePanels();
        toast('Registro eliminado.');
    } catch (err) {
        status($('[data-panel="record-editor"]'), err.message, 'error');
    }
});

$('[data-action="bulk-delete"]').addEventListener('click', async () => {
    const ids = [...S.selected];
    if (!window.confirm(`¿Eliminar ${plural(ids.length, 'registro', 'registros')}? No se puede deshacer.`)) return;
    try {
        const n = await deleteRecords(ids);
        toast(`${plural(n, 'registro eliminado', 'registros eliminados')}.`);
    } catch (err) {
        toast(err.message);
    }
});

/* ───────── importar ───────── */

const importPanel = $('[data-panel="import"]');
let importTab = 'paste';

function showImportStep(step) {
    $$('[data-import-step]', importPanel).forEach((s) => (s.hidden = s.dataset.importStep !== step));
    $('[data-action="import-back"]', importPanel).hidden = step !== 'map';
    $('[data-action="do-import"]', importPanel).hidden = step !== 'map';
}

$('[data-action="import"]').addEventListener('click', () => {
    $('[data-paste]').value = '';
    $('[data-file]').value = '';
    showImportStep('source');
    openPanel('import');
});
$$('[data-import-tab]', importPanel).forEach((tab) => tab.addEventListener('click', () => {
    importTab = tab.dataset.importTab;
    $$('[data-import-tab]', importPanel).forEach((t) => t.setAttribute('aria-selected', String(t === tab)));
    $$('[data-import-pane]', importPanel).forEach((p) => (p.hidden = p.dataset.importPane !== importTab));
}));
$('[data-action="import-back"]').addEventListener('click', () => showImportStep('source'));

$('[data-action="analyze"]').addEventListener('click', async () => {
    try {
        let rows;
        if (importTab === 'paste') {
            const text = $('[data-paste]').value;
            if (!text.trim()) throw new Error('Pega primero los datos.');
            rows = parseTable(text).rows;
        } else {
            const file = $('[data-file]').files[0];
            if (!file) throw new Error('Elige un archivo.');
            if (file.size > 15 * 1024 * 1024) throw new Error('El archivo supera 15 MB. Divídelo en partes.');
            if (/\.xlsx$/i.test(file.name)) {
                const { readXlsx } = await import('../data/xlsx.js');
                rows = await readXlsx(file);
            } else if (/\.(csv|txt|tsv)$/i.test(file.name)) {
                rows = parseTable(await file.text()).rows;
            } else {
                throw new Error('Formato no soportado. Usa .csv, .txt o .xlsx (si es .xls antiguo, guárdalo como .xlsx desde Excel).');
            }
        }
        if (!rows.length) throw new Error('No se encontraron datos.');
        if (rows.length > cfg.max_records + 1) throw new Error(`Hay ${rows.length.toLocaleString('es-CL')} filas; el máximo por base de datos es ${cfg.max_records.toLocaleString('es-CL')}.`);
        S.importRows = rows;
        $('[data-has-header]').checked = looksLikeHeader(rows[0]);
        buildMapping();
        showImportStep('map');
        status(importPanel, '');
    } catch (err) {
        status(importPanel, err.message || 'No se pudo leer el archivo.', 'error');
    }
});

function buildMapping() {
    const rows = S.importRows;
    const header = $('[data-has-header]').checked;
    const data = header ? rows.slice(1) : rows;
    const meta = S.current.meta;
    const custom = meta.campos || [];
    const width = rows[0].length;
    const allStd = [...STANDARD_FIELDS, COMMENTS_FIELD];
    const used = new Set();
    const trs = [];
    for (let i = 0; i < width; i++) {
        const title = header ? rows[0][i] || `Columna ${i + 1}` : `Columna ${i + 1}`;
        const examples = data.map((r) => r[i]).filter(Boolean).slice(0, 3).join(' · ');
        const select = el('select');
        select.dataset.col = i;
        select.setAttribute('aria-label', `Guardar columna ${title} como`);
        const std = el('optgroup', { label: 'Campos estándar' });
        std.append(...allStd.map((f) => new Option(f.label, f.key)));
        const cus = el('optgroup', { label: 'Campos de esta base' });
        cus.append(...custom.map((f) => new Option(f.label, f.key)));
        select.append(new Option('No importar', ''), std);
        if (custom.length) select.append(cus);
        if (header && rows[0][i]) select.append(new Option(`Crear campo «${rows[0][i]}»`, '__new__'));
        let guess = header ? guessField(rows[0][i], custom) : guessFromValues(data.map((r) => r[i]));
        if (guess && used.has(guess)) guess = null;
        if (guess) used.add(guess);
        select.value = guess || (header && rows[0][i] ? '__new__' : '');
        select.addEventListener('change', updateImportSummary);
        trs.push(el('tr', {}, el('th', { scope: 'row', textContent: title }), el('td', { className: 'muted small', textContent: examples || '—' }), el('td', {}, select)));
    }
    $('[data-map]').replaceChildren(...trs);
    updateImportSummary();
}

/** Sin encabezados: reconoce correos, teléfonos y RUT por su contenido. */
function guessFromValues(values) {
    const sample = values.filter(Boolean).slice(0, 20);
    if (!sample.length) return null;
    const share = (fn) => sample.filter(fn).length / sample.length;
    if (share(isEmail) > 0.6) return 'correo';
    if (share(isValidRut) > 0.6) return 'rut';
    if (share((v) => isPhone(v) && v.replace(/\D/g, '').length >= 8) > 0.6) return 'telefono';
    return null;
}

$('[data-has-header]').addEventListener('change', buildMapping);

const dedupeKey = (values) => (values.correo ? `c:${values.correo.toLowerCase().trim()}` : values.rut ? `r:${cleanRut(values.rut)}` : null);

function plannedImport() {
    const rows = S.importRows;
    const header = $('[data-has-header]').checked;
    const data = header ? rows.slice(1) : rows;
    const mapping = $$('select[data-col]', importPanel).map((s) => ({ col: Number(s.dataset.col), to: s.value, title: header ? rows[0][Number(s.dataset.col)] : '' }));
    const existing = new Map();
    for (const r of S.records) {
        const k = dedupeKey(r.values);
        if (k) existing.set(k, r);
    }
    const seen = new Set();
    const items = [];
    let dupes = 0;
    for (const row of data) {
        const values = {};
        for (const m of mapping) {
            if (!m.to || !row[m.col]) continue;
            const key = m.to === '__new__' ? `__new__${m.col}` : m.to;
            values[key] = values[key] ? `${values[key]} ${row[m.col]}` : row[m.col];
        }
        if (!Object.keys(values).length) continue;
        if (values.rut && isValidRut(values.rut)) values.rut = formatRut(values.rut);
        const k = dedupeKey(values);
        const match = k ? existing.get(k) : null;
        const dupeInFile = k && seen.has(k);
        if (k) seen.add(k);
        if (match || dupeInFile) dupes++;
        const excluded = excludedBy(values, S.dr?.exclusiones);
        items.push({ values, match, dupeInFile, excluded });
    }
    return { mapping, items, dupes, excluded: items.filter((i) => i.excluded).length };
}

function updateImportSummary() {
    if (!S.importRows) return;
    const { items, dupes, mapping, excluded } = plannedImport();
    const newFields = mapping.filter((m) => m.to === '__new__').length;
    $('[data-import-summary]').textContent = `${plural(items.length - excluded, 'registro', 'registros')} para importar`
        + (excluded ? ` · ${plural(excluded, 'persona pidió', 'personas pidieron')} no estar en nuestras bases (supresión u oposición): no se importará${excluded === 1 ? '' : 'n'}` : '')
        + (dupes ? ` · ${plural(dupes, 'posible duplicado', 'posibles duplicados')} (mismo correo o RUT)` : '')
        + (newFields ? ` · ${plural(newFields, 'campo nuevo', 'campos nuevos')}` : '');
}

$('[data-action="do-import"]').addEventListener('click', async (e) => {
    const list = S.current;
    const mode = $('[data-dupes]').value;
    const btn = e.currentTarget;
    try {
        btn.disabled = true;
        const plan = plannedImport();
        if (!plan.items.length) throw new Error('No hay datos para importar con este emparejamiento.');

        // 1) campos nuevos y campos estándar usados que estaban ocultos
        const meta = structuredClone(list.meta);
        meta.campos ??= [];
        meta.campos_estandar ??= [...DEFAULT_VISIBLE];
        const newKeys = {};
        for (const m of plan.mapping.filter((x) => x.to === '__new__')) {
            const label = String(m.title || `Columna ${m.col + 1}`).slice(0, 60);
            const key = newFieldKey(label, [...meta.campos.map((c) => c.key), ...STANDARD_FIELDS.map((f) => f.key)]);
            meta.campos.push({ key, label, type: 'text', options: [] });
            newKeys[`__new__${m.col}`] = key;
        }
        for (const m of plan.mapping) {
            if (STANDARD_FIELDS.some((f) => f.key === m.to) && !meta.campos_estandar.includes(m.to)) meta.campos_estandar.push(m.to);
        }
        if (JSON.stringify(meta) !== JSON.stringify(list.meta)) await saveMeta(list, meta);

        // 2) registros finales según la regla de duplicados
        const out = [];
        let skipped = 0;
        let excludedCount = 0;
        for (const it of plan.items) {
            if (it.excluded) {
                excludedCount++;
                continue;
            }
            const values = Object.fromEntries(Object.entries(it.values).map(([k, v]) => [newKeys[k] ?? k, v]));
            if ((it.match || it.dupeInFile) && mode === 'skip') {
                skipped++;
                continue;
            }
            if (it.match && mode === 'update') out.push({ uuid: it.match.uuid, values: { ...it.match.values, ...values } });
            else out.push({ uuid: crypto.randomUUID(), values });
        }
        if (S.records.length + out.filter((o) => !S.records.some((r) => r.uuid === o.uuid)).length > cfg.max_records) {
            throw new Error(`La base superaría el máximo de ${cfg.max_records.toLocaleString('es-CL')} registros.`);
        }

        // 3) cifrar y enviar en lotes
        let done = 0;
        for (let i = 0; i < out.length; i += cfg.batch) {
            const chunk = out.slice(i, i + cfg.batch);
            const records = await Promise.all(chunk.map(async (r) => ({ uuid: r.uuid, ciphertext: await L.encryptRecord(list.key, list.uuid, r.uuid, r.values) })));
            await api(`${API}/${list.uuid}/registros`, { body: { records, origen: importTab === 'paste' ? 'pegado' : 'archivo' } });
            done += chunk.length;
            status(importPanel, `Importando… ${done.toLocaleString('es-CL')} de ${out.length.toLocaleString('es-CL')}`);
        }
        closePanels();
        await loadRecords();
        renderListHead();
        toast(`Importación lista: ${plural(out.length, 'registro guardado', 'registros guardados')}${skipped ? `, ${plural(skipped, 'duplicado omitido', 'duplicados omitidos')}` : ''}${excludedCount ? `, ${plural(excludedCount, 'persona excluida', 'personas excluidas')} por solicitud de supresión u oposición` : ''}.`);
    } catch (err) {
        status(importPanel, err.message, 'error');
    } finally {
        btn.disabled = false;
    }
});

/* ───────── exportar ───────── */

const exportForm = $('[data-export-form]');

function openExport(scope = 'todos') {
    const fields = listFields(S.current.meta);
    $('[data-export-columns]').replaceChildren(...fields.map((f) => {
        const cb = el('input', { type: 'checkbox', checked: true });
        cb.dataset.col = f.key;
        return el('label', { className: 'check' }, cb, el('span', { textContent: f.label }));
    }));
    const counts = { todos: S.records.length, filtrados: filteredRecords().length, seleccionados: S.selected.size };
    for (const [k, n] of Object.entries(counts)) {
        $(`[data-scope-count="${k}"]`).textContent = `(${n.toLocaleString('es-CL')})`;
        exportForm.querySelector(`input[name=alcance][value=${k}]`).disabled = n === 0 && k !== 'todos';
    }
    exportForm.querySelector(`input[name=alcance][value=${S.selected.size && scope === 'seleccionados' ? 'seleccionados' : 'todos'}]`).checked = true;
    openPanel('export');
}

$('[data-action="export"]').addEventListener('click', () => openExport());
$('[data-action="bulk-export"]').addEventListener('click', () => openExport('seleccionados'));

exportForm.addEventListener('submit', async (e) => {
    e.preventDefault();
    const list = S.current;
    const formato = exportForm.querySelector('input[name=formato]:checked').value;
    const alcance = exportForm.querySelector('input[name=alcance]:checked').value;
    const keys = new Set($$('[data-col]', exportForm).filter((c) => c.checked).map((c) => c.dataset.col));
    const fields = listFields(list.meta).filter((f) => keys.has(f.key));
    if (!fields.length) return status($('[data-panel="export"]'), 'Elige al menos una columna.', 'error');
    const records = alcance === 'filtrados' ? filteredRecords() : alcance === 'seleccionados' ? S.records.filter((r) => S.selected.has(r.uuid)) : S.records;
    const usable = records.filter((r) => !r.error);
    const header = fields.map((f) => f.label);
    const rows = usable.map((r) => fields.map((f) => cellText(f, r.values[f.key])));
    const name = `${slug(list.meta.nombre)}-${today()}`;

    if (formato === 'csv') download('﻿' + toDelimited(header, rows, ','), `${name}.csv`, 'text/csv;charset=utf-8');
    else if (formato === 'txt') download('﻿' + toDelimited(header, rows, '\t'), `${name}.txt`, 'text/plain;charset=utf-8');
    else {
        const subtitle = `${companyName() || 'Bóveda'} · exportado el ${new Date().toLocaleString('es-CL')} · ${plural(rows.length, 'registro', 'registros')}`;
        download(buildPdf({ title: list.meta.nombre, subtitle, header, rows }), `${name}.pdf`, 'application/pdf');
    }
    try {
        await api(`${API}/${list.uuid}/exportada`, { body: { formato, cantidad: rows.length } });
    } catch {
        /* la descarga ya ocurrió; el registro de auditoría es secundario */
    }
    closePanels();
    toast(`Se descargó ${formato.toUpperCase()} con ${plural(rows.length, 'registro', 'registros')}.`);
});

/* ───────── mover registros ───────── */

const moveForm = $('[data-move-form]');
$('[data-action="bulk-move"]').addEventListener('click', () => {
    const targets = S.lists.filter((l) => l.uuid !== S.current.uuid && canEdit(l) && !l.error);
    if (!targets.length) return toast('No tienes otra base de datos donde puedas agregar registros.');
    field(moveForm, 'target').replaceChildren(...targets.map((l) => new Option(l.meta.nombre, l.uuid)));
    openPanel('move');
});

moveForm.addEventListener('submit', async (e) => {
    e.preventDefault();
    const source = S.current;
    const target = S.lists.find((l) => l.uuid === field(moveForm, 'target').value);
    const moving = S.records.filter((r) => S.selected.has(r.uuid) && !r.error);
    if (!target || !moving.length) return;
    try {
        await busy(moveForm, 'Moviendo…', async () => {
            // campos que la base de destino no tiene
            const meta = structuredClone(target.meta);
            meta.campos ??= [];
            meta.campos_estandar ??= [...DEFAULT_VISIBLE];
            const srcCustom = Object.fromEntries((source.meta.campos || []).map((c) => [c.key, c]));
            for (const k of new Set(moving.flatMap((r) => Object.keys(r.values)))) {
                if (STANDARD_FIELDS.some((f) => f.key === k)) {
                    if (!meta.campos_estandar.includes(k)) meta.campos_estandar.push(k);
                } else if (k !== 'comentarios' && !meta.campos.some((c) => c.key === k) && srcCustom[k]) {
                    meta.campos.push({ ...srcCustom[k] });
                }
            }
            if (JSON.stringify(meta) !== JSON.stringify(target.meta)) await saveMeta(target, meta);
            for (let i = 0; i < moving.length; i += cfg.batch) {
                const chunk = moving.slice(i, i + cfg.batch);
                const records = await Promise.all(chunk.map(async (r) => {
                    const uuid = crypto.randomUUID(); // nuevo registro, cifrado con la llave de la base de destino
                    return { uuid, ciphertext: await L.encryptRecord(target.key, target.uuid, uuid, r.values) };
                }));
                await api(`${API}/${target.uuid}/registros`, { body: { records, origen: 'movimiento' } });
            }
            await deleteRecords(moving.map((r) => r.uuid));
            target.record_count += moving.length;
        });
        closePanels();
        toast(`${plural(moving.length, 'registro movido', 'registros movidos')} a «${target.meta.nombre}».`);
    } catch (err) {
        status($('[data-panel="move"]'), err.message, 'error');
    }
});

/* ───────── compartir ───────── */

const sharePanel = $('[data-panel="share"]');
const shareForm = $('[data-share-form]');

async function openShare() {
    $('[data-share-title]').textContent = S.current.meta.nombre;
    try {
        S.recipients ??= (await api(cfg.recipients_url, { method: 'GET' })).recipients;
    } catch (err) {
        return toast(err.message);
    }
    renderShares();
    openPanel('share');
}

function renderShares() {
    const l = S.current;
    const tpl = $('#share-row-template');
    const rows = (l.shares || []).map((s) => {
        const li = tpl.content.firstElementChild.cloneNode(true);
        li.dataset.userId = s.user_id;
        li.querySelector('[data-f="name"]').textContent = s.name;
        li.querySelector('[data-f="email"]').textContent = s.email + (s.active ? '' : ' · cuenta suspendida');
        li.querySelector('[data-f="permission"]').textContent = s.permission === 'edit' ? 'Ver y editar' : 'Solo ver';
        return li;
    });
    $('[data-share-list]').replaceChildren(...rows);
    $('[data-share-empty]').hidden = rows.length > 0;
    const shared = new Set((l.shares || []).map((s) => s.user_id));
    field(shareForm, 'user_id').replaceChildren(
        new Option(S.recipients.length ? 'Elige una persona…' : 'No hay otras cuentas activas', ''),
        ...S.recipients.map((r) => new Option(`${r.name} (${r.email})${shared.has(r.user_id) ? ' — ya tiene acceso: cambiar permiso' : ''}`, String(r.user_id))),
    );
    $('[data-recipient-fp]').textContent = '—';
}

$('[data-action="share-list"]').addEventListener('click', openShare);
field(shareForm, 'user_id').addEventListener('change', async (e) => {
    const r = S.recipients.find((x) => String(x.user_id) === e.target.value);
    $('[data-recipient-fp]').textContent = r ? await C.fingerprint(r.public_key) : '—';
});

async function refreshCurrentShares() {
    await loadLists();
    const fresh = S.lists.find((l) => l.uuid === S.current.uuid);
    if (fresh) {
        S.current.shares = fresh.shares;
        S.current.updated_at = fresh.updated_at;
    }
    renderShares();
    renderListHead();
}

shareForm.addEventListener('submit', async (e) => {
    e.preventDefault();
    const r = S.recipients.find((x) => String(x.user_id) === field(shareForm, 'user_id').value);
    if (!r) return status(sharePanel, 'Elige una persona.', 'error');
    const permission = field(shareForm, 'permission').value;
    try {
        await busy(shareForm, 'Compartiendo…', async () => {
            const sealed_key = await L.sealListKey(S.current.key, r.public_key);
            await api(`${API}/${S.current.uuid}/compartir`, { body: { user_id: r.user_id, sealed_key, permission } });
        });
        await refreshCurrentShares();
        status(sharePanel, `Listo: ${r.name} ya tiene acceso.`, 'ok');
    } catch (err) {
        status(sharePanel, err.message, 'error');
    }
});

$('[data-share-list]').addEventListener('click', async (e) => {
    const btn = e.target.closest('[data-act="revoke"]');
    if (!btn) return;
    const userId = Number(btn.closest('[data-user-id]').dataset.userId);
    const s = S.current.shares.find((x) => x.user_id === userId);
    if (!window.confirm(`¿Quitar el acceso de ${s.name}? Dejará de ver esta base de datos de inmediato. Si descargó una exportación antes, esa copia seguirá en su poder.`)) return;
    try {
        await api(`${API}/${S.current.uuid}/revocar`, { body: { user_id: userId } });
        await refreshCurrentShares();
        status(sharePanel, `Se quitó el acceso de ${s.name}.`, 'ok');
    } catch (err) {
        status(sharePanel, err.message, 'error');
    }
});

/* ───────── paneles, bloqueo y arranque ───────── */

/* ───────── derechos del titular: buscar personas en todas las bases ───────── */

// key de un registro en los resultados: "<lista>|<registro>"
const DR = {
    context: null, criteria: [], results: [], selected: new Set(), searched: 0,
    done: { rectificados: 0, eliminados: 0, exportados: 0 }, annex: new Map(),
};
S.dr = { mias: [], todas: [], admins: [], exclusiones: [], admin: false };
const drKey = (list, row) => `${list.uuid}|${row.uuid}`;
const ID_FIELDS = ['nombre', 'apellido', 'correo', 'telefono', 'celular', 'rut', 'empresa', 'cargo'];

function resetPeople() {
    Object.assign(DR, { context: null, criteria: [], results: [], searched: 0, done: { rectificados: 0, eliminados: 0, exportados: 0 } });
    DR.selected.clear();
    DR.annex.clear();
    $('[data-people-results]').replaceChildren();
    $('[data-people-status]').textContent = '';
}

/** Descifra todos los registros de una base (sin tocar la base abierta). */
async function decryptAllRecords(list) {
    const res = await api(`${API}/${list.uuid}/registros`, { method: 'GET' });
    const out = [];
    for (const r of res.records) {
        try {
            out.push({ uuid: r.uuid, values: await L.decryptRecord(list.key, list.uuid, r.uuid, r.ciphertext) });
        } catch {
            /* registro ilegible: se omite */
        }
    }
    return out;
}

async function runPeopleSearch(criteria) {
    DR.criteria = criteria;
    DR.results = [];
    DR.selected.clear();
    const lists = S.lists.filter((l) => !l.error);
    const statusEl = $('[data-people-status]');
    $('[data-people-results]').replaceChildren();
    $('[data-people-bulk]').hidden = true;
    for (const [i, list] of lists.entries()) {
        statusEl.textContent = `Revisando base ${i + 1} de ${lists.length} (${list.meta.nombre})…`;
        let records = [];
        try {
            records = await decryptAllRecords(list);
        } catch {
            continue;
        }
        const rows = records.map((r) => ({ ...r, reasons: matchRecord(r.values, criteria) })).filter((r) => r.reasons.length);
        if (rows.length) DR.results.push({ list, rows });
    }
    DR.searched = lists.length;
    // se marcan solos los que coinciden por correo, RUT o teléfono; los que solo coinciden por nombre se revisan a mano
    for (const g of DR.results) for (const r of g.rows) if (r.reasons.some((x) => x.strong)) DR.selected.add(drKey(g.list, r));
    renderPeople();
}

function peopleColumns(group) {
    const fields = listFields(group.list.meta);
    const used = fields.filter((f) => group.rows.some((r) => r.values[f.key]));
    const ids = used.filter((f) => ID_FIELDS.includes(f.key));
    return (ids.length ? ids : used).slice(0, 6);
}

function renderPeople() {
    const box = $('[data-people-results]');
    const total = DR.results.reduce((n, g) => n + g.rows.length, 0);
    const ctx = DR.context;
    $('[data-people-context]').hidden = !ctx;
    if (ctx) {
        $('[data-context-title]').textContent = `Revisión de la solicitud ${ctx.folio} · ${ctx.tipo_label}`;
        $('[data-context-ids]').textContent = `Titular: ${titularText(ctx.titular)}`;
    }
    if (!DR.criteria.length) {
        box.replaceChildren();
        $('[data-people-bulk]').hidden = true;
        return;
    }
    $('[data-people-status]').textContent = total
        ? `${plural(total, 'registro coincide', 'registros coinciden')} en ${plural(DR.results.length, 'base', 'bases')} (se revisaron ${plural(DR.searched, 'base', 'bases')}).`
        : `Sin coincidencias en ${plural(DR.searched, 'base', 'bases')} revisadas.`;
    box.replaceChildren(...DR.results.map((g) => {
        const cols = peopleColumns(g);
        const editable = canEdit(g.list);
        const all = el('input', { type: 'checkbox', checked: g.rows.every((r) => DR.selected.has(drKey(g.list, r))) });
        all.dataset.groupAll = g.list.uuid;
        all.setAttribute('aria-label', `Seleccionar todos en ${g.list.meta.nombre}`);
        const head = el('tr', {}, el('th', { scope: 'col' }, all), el('th', { scope: 'col', textContent: 'Coincide por' }), ...cols.map((f) => el('th', { scope: 'col', textContent: f.label })));
        const rows = g.rows.map((r) => {
            const cb = el('input', { type: 'checkbox', checked: DR.selected.has(drKey(g.list, r)) });
            cb.dataset.drKey = drKey(g.list, r);
            cb.setAttribute('aria-label', 'Seleccionar registro');
            const why = [...new Set(r.reasons.map((x) => kindLabel(x.kind)))].join(', ');
            const weak = !r.reasons.some((x) => x.strong);
            return el('tr', { className: weak ? 'dr-weak' : '' },
                el('td', {}, cb),
                labeled(weak ? `${why} (revisar)` : why, 'Coincide por'),
                ...cols.map((f) => labeled(cellText(f, r.values[f.key]), f.label)));
        });
        const badge = el('span', { className: `badge${editable ? '' : ' warn'}`, textContent: editable ? accessText(g.list) : `${accessText(g.list)}: pide al dueño que lo cambie` });
        return el('section', { className: 'card dr-group' },
            el('div', { className: 'section-row' }, el('h3', { textContent: g.list.meta.nombre }), badge),
            el('div', { className: 'records-wrap' }, el('table', { className: 'records' }, el('thead', {}, head), el('tbody', {}, ...rows))));
    }));
    renderPeopleBulk();
}

function renderPeopleBulk() {
    const n = DR.selected.size;
    $('[data-people-bulk]').hidden = n === 0;
    $('[data-people-count]').textContent = `${plural(n, 'registro seleccionado', 'registros seleccionados')}`;
    const editable = selectedGroups().some(({ list }) => canEdit(list));
    $('[data-action="people-rectify"]').disabled = !editable;
    $('[data-action="people-delete"]').disabled = !editable;
}

/** Selección agrupada por base: [{ list, rows }] */
function selectedGroups() {
    return DR.results.map((g) => ({ list: g.list, rows: g.rows.filter((r) => DR.selected.has(drKey(g.list, r))) })).filter((g) => g.rows.length);
}

/** Copia de los datos tal como estaban antes de cambiarlos (anexo para el titular). */
function captureAnnex(list, row) {
    const k = drKey(list, row);
    if (DR.annex.has(k)) return;
    const fields = listFields(list.meta);
    const campos = fields.filter((f) => row.values[f.key]).map((f) => [f.label, cellText(f, row.values[f.key])]);
    DR.annex.set(k, { base: list.meta.nombre, campos });
}

$('[data-people-results]').addEventListener('change', (e) => {
    const t = e.target;
    if (t.dataset.drKey) {
        if (t.checked) DR.selected.add(t.dataset.drKey);
        else DR.selected.delete(t.dataset.drKey);
    } else if (t.dataset.groupAll) {
        const g = DR.results.find((x) => x.list.uuid === t.dataset.groupAll);
        for (const r of g?.rows ?? []) {
            if (t.checked) DR.selected.add(drKey(g.list, r));
            else DR.selected.delete(drKey(g.list, r));
        }
        $$(`[data-dr-key^="${g.list.uuid}|"]`).forEach((cb) => (cb.checked = t.checked));
    }
    renderPeopleBulk();
});

$('[data-people-form]').addEventListener('submit', async (e) => {
    e.preventDefault();
    const q = field(e.currentTarget, 'q').value.trim();
    const criteria = criteriaFrom(q);
    if (!criteria.length) return toast('Escribe al menos 3 letras, un correo, un RUT o un teléfono.');
    await busy(e.currentTarget, 'Buscando…', () => runPeopleSearch(criteria));
});

$('[data-action="search-content"]').addEventListener('click', () => {
    const q = $('[data-lists-search]').value.trim();
    DR.context = null;
    window.location.hash = '#buscar';
    field($('[data-people-form]'), 'q').value = q;
    $('[data-people-form]').requestSubmit();
});

$('[data-action="people-clear"]').addEventListener('click', () => {
    DR.selected.clear();
    renderPeople();
});

const folioParam = () => (DR.context ? { solicitud: DR.context.folio } : {});

/* Rectificar: un campo, el mismo valor, en todos los registros elegidos */
const rectifyForm = $('[data-rectify-form]');
$('[data-action="people-rectify"]').addEventListener('click', () => {
    const groups = selectedGroups();
    const options = new Map();
    for (const g of groups.filter((x) => canEdit(x.list))) for (const f of listFields(g.list.meta)) if (!options.has(f.key)) options.set(f.key, f.label);
    field(rectifyForm, 'campo').replaceChildren(...[...options].map(([k, label]) => new Option(label, k)));
    field(rectifyForm, 'valor').value = '';
    field(rectifyForm, 'vaciar').checked = false;
    const ro = groups.filter((g) => !canEdit(g.list)).reduce((n, g) => n + g.rows.length, 0);
    $('[data-rectify-scope]').textContent = `Se aplicará a los registros seleccionados de las bases donde puedes editar.${ro ? ` ${plural(ro, 'registro está', 'registros están')} en bases de solo lectura y no se cambiará${ro === 1 ? '' : 'n'}.` : ''}`;
    openPanel('rectify');
});

rectifyForm.addEventListener('submit', async (e) => {
    e.preventDefault();
    const key = field(rectifyForm, 'campo').value;
    const vaciar = field(rectifyForm, 'vaciar').checked;
    const valor = field(rectifyForm, 'valor').value.trim();
    const panel = $('[data-panel="rectify"]');
    if (!key) return status(panel, 'Elige un campo.', 'error');
    if (!vaciar && !valor) return status(panel, 'Escribe el nuevo valor o marca "Dejar el campo vacío".', 'error');
    let changed = 0;
    try {
        await busy(rectifyForm, 'Aplicando…', async () => {
            for (const g of selectedGroups().filter((x) => canEdit(x.list) && listFields(x.list.meta).some((f) => f.key === key))) {
                const f = listFields(g.list.meta).find((x) => x.key === key);
                let v = valor;
                if (f.type === 'rut' && v && isValidRut(v)) v = formatRut(v);
                const updated = g.rows.map((r) => {
                    captureAnnex(g.list, r);
                    const values = { ...r.values };
                    if (vaciar) delete values[key];
                    else values[key] = v;
                    return { row: r, values };
                });
                for (let i = 0; i < updated.length; i += cfg.batch) {
                    const chunk = updated.slice(i, i + cfg.batch);
                    const records = await Promise.all(chunk.map(async (u) => ({ uuid: u.row.uuid, ciphertext: await L.encryptRecord(g.list.key, g.list.uuid, u.row.uuid, u.values) })));
                    await api(`${API}/${g.list.uuid}/registros`, { body: { records, origen: 'derechos', ...folioParam() } });
                }
                for (const u of updated) u.row.values = u.values;
                changed += updated.length;
            }
        });
        DR.done.rectificados += changed;
        closePanels();
        renderPeople();
        toast(`${plural(changed, 'registro rectificado', 'registros rectificados')}.`);
    } catch (err) {
        status(panel, err.message, 'error');
    }
});

$('[data-action="people-delete"]').addEventListener('click', async () => {
    const groups = selectedGroups().filter((g) => canEdit(g.list));
    const n = groups.reduce((a, g) => a + g.rows.length, 0);
    if (!n || !window.confirm(`¿Eliminar ${plural(n, 'registro', 'registros')} de ${plural(groups.length, 'base', 'bases')}? No se puede deshacer.`)) return;
    let deleted = 0;
    try {
        for (const g of groups) {
            g.rows.forEach((r) => captureAnnex(g.list, r));
            const uuids = g.rows.map((r) => r.uuid);
            const res = await api(`${API}/${g.list.uuid}/registros/eliminar`, { body: { uuids, ...folioParam() } });
            deleted += res.deleted;
            g.list.record_count = res.total;
            const gone = new Set(uuids);
            const res0 = DR.results.find((x) => x.list === g.list);
            res0.rows = res0.rows.filter((r) => !gone.has(r.uuid));
            uuids.forEach((u) => DR.selected.delete(`${g.list.uuid}|${u}`));
        }
        DR.results = DR.results.filter((g) => g.rows.length);
        DR.done.eliminados += deleted;
        renderPeople();
        toast(`${plural(deleted, 'registro eliminado', 'registros eliminados')}.`);
    } catch (err) {
        toast(err.message);
    }
});

$('[data-action="people-export"]').addEventListener('click', async () => {
    const groups = selectedGroups();
    const rows = [];
    for (const g of groups) {
        for (const r of g.rows) {
            captureAnnex(g.list, r);
            for (const f of listFields(g.list.meta)) if (r.values[f.key]) rows.push([g.list.meta.nombre, f.label, cellText(f, r.values[f.key])]);
        }
    }
    const n = groups.reduce((a, g) => a + g.rows.length, 0);
    download('﻿' + toDelimited(['Base de datos', 'Campo', 'Valor'], rows, ','), `datos-titular-${DR.context?.folio ?? today()}.csv`, 'text/csv;charset=utf-8');
    for (const g of groups) {
        try {
            await api(`${API}/${g.list.uuid}/exportada`, { body: { formato: 'csv', cantidad: g.rows.length, ...folioParam() } });
        } catch {
            /* la descarga ya ocurrió */
        }
    }
    DR.done.exportados += n;
    toast(`Se descargó la copia de ${plural(n, 'registro', 'registros')}.`);
});

/* ───────── solicitudes de derechos ───────── */

const titularText = (t) => [t?.nombre, t?.correo, t?.rut, t?.telefono].filter(Boolean).join(' · ') || '—';
const fmtDay = (ymd) => (ymd ? ymd.split('-').reverse().join('/') : '—');
const plazoText = (s) => (s.dias_restantes < 0 ? `venció hace ${plural(-s.dias_restantes, 'día', 'días')}` : s.dias_restantes === 0 ? 'vence hoy' : `quedan ${plural(s.dias_restantes, 'día', 'días')}`);
const REVIEW_LABELS = { pendiente: 'Pendiente', sin_coincidencias: 'Sin coincidencias', procesado: 'Procesado', sin_bases: 'Sin bases de datos' };

async function loadRequests() {
    try {
        S.dr = await api(cfg.solicitudes_url, { method: 'GET' });
    } catch {
        S.dr = { mias: [], todas: [], admins: [], exclusiones: [], admin: false };
    }
    const pending = S.dr.mias.filter((m) => m.mi_estado === 'pendiente').length;
    const pill = $('[data-requests-pill]');
    pill.hidden = pending === 0;
    pill.textContent = String(pending);
    if (S.ready && window.location.hash === '#solicitudes') renderRequests();
}

function renderRequests() {
    const mine = S.dr.mias ?? [];
    $('[data-my-requests-empty]').hidden = mine.length > 0;
    $('[data-my-requests-list]').replaceChildren(...mine.map((s) => {
        const btn = el('button', { type: 'button', className: 'btn small', textContent: s.mi_estado === 'pendiente' ? 'Revisar mis bases' : 'Revisar de nuevo' });
        btn.dataset.review = s.folio;
        const done = s.mi_estado !== 'pendiente';
        return el('li', { className: `dr-item${done ? ' done' : ''}` },
            el('div', {},
                el('strong', { textContent: `${s.folio} · ${s.tipo_label}` }),
                el('p', { className: 'small', textContent: `Titular: ${titularText(s.titular)}` }),
                el('p', { className: `small ${s.dias_restantes <= 5 ? 'danger-text' : 'muted'}`, textContent: `Responder antes del ${fmtDay(s.vence_el)} (${plazoText(s)})${s.prorrogada ? ' · plazo prorrogado' : ''}` })),
            el('div', { className: 'row' }, el('span', { className: `badge${done ? ' brand' : ''}`, textContent: REVIEW_LABELS[s.mi_estado] ?? s.mi_estado }), btn));
    }));

    const adminBox = $('[data-admin-requests]');
    adminBox.hidden = !S.dr.admin;
    if (!S.dr.admin) return;
    const all = S.dr.todas ?? [];
    $('[data-requests-empty]').hidden = all.length > 0;
    const rows = [];
    for (const s of all) {
        const done = s.revisiones.filter((r) => r.estado !== 'pendiente').length;
        const actions = el('td', { className: 'actions' });
        const add = (label, action, cls = 'secondary') => {
            const b = el('button', { type: 'button', className: `btn small ${cls}`, textContent: label });
            b.dataset.requestAction = action;
            b.dataset.folio = s.folio;
            actions.append(b);
        };
        add('Detalle', 'detail');
        add('Certificado', 'certificate');
        if (s.estado === 'abierta' && !s.prorrogada && s.tipo !== 'bloqueo') add('Prorrogar', 'extend');
        if (s.estado === 'abierta') add('Cerrar', 'close');
        const plazo = s.estado === 'cerrada' ? `Cerrada${s.cerrada_el ? ` el ${fmtDate(s.cerrada_el)}` : ''}` : `${fmtDay(s.vence_el)} · ${plazoText(s)}`;
        const tr = el('tr', {},
            labeled(s.folio, 'Folio'),
            labeled(s.tipo_label, 'Tipo'),
            labeled(titularText(s.titular), 'Titular'),
            labeled(plazo, 'Plazo'),
            labeled(`${done} de ${s.revisiones.length}`, 'Revisiones'),
            actions);
        if (s.estado === 'abierta' && s.dias_restantes <= 5) tr.classList.add('dr-urgent');
        const detail = el('tr', { className: 'dr-detail' }, el('td', { colSpan: 6 }, el('ul', { className: 'dr-reviews' }, ...s.revisiones.map((r) => {
            const c = r.resumen ?? {};
            const counts = r.resumen ? ` · ${c.bases_revisadas ?? 0} bases revisadas, ${c.coincidencias ?? 0} coincidencias, ${c.rectificados ?? 0} rectificados, ${c.eliminados ?? 0} eliminados, ${c.exportados ?? 0} exportados${c.solo_lectura ? `, ${c.solo_lectura} en bases de solo lectura` : ''}` : '';
            return el('li', { textContent: `${r.nombre}: ${REVIEW_LABELS[r.estado] ?? r.estado}${counts}${r.revisado_el ? ` (${fmtDate(r.revisado_el)})` : ''}${r.notas ? ` · Nota: ${r.notas}` : ''}` });
        })), s.respuesta ? el('p', { className: 'small', textContent: `Respuesta al titular: ${s.respuesta}` }) : null));
        detail.hidden = true;
        detail.dataset.detailOf = s.folio;
        rows.push(tr, detail);
    }
    $('[data-requests-rows]').replaceChildren(...rows);
}

$('[data-my-requests-list]').addEventListener('click', async (e) => {
    const folio = e.target.closest('[data-review]')?.dataset.review;
    if (!folio) return;
    const s = S.dr.mias.find((x) => x.folio === folio);
    resetPeople();
    DR.context = s;
    window.location.hash = '#buscar';
    field($('[data-people-form]'), 'q').value = s.titular?.correo || s.titular?.rut || s.titular?.telefono || s.titular?.nombre || '';
    await runPeopleSearch(criteriaFrom(s.titular));
});

$('[data-action="leave-context"]').addEventListener('click', () => {
    resetPeople();
    window.location.hash = '#solicitudes';
});

$('[data-action="finish-review"]').addEventListener('click', async (e) => {
    const s = DR.context;
    if (!s) return;
    // lo que sigue seleccionado también va al anexo (p. ej. solicitudes de acceso)
    for (const g of selectedGroups()) g.rows.forEach((r) => captureAnnex(g.list, r));
    const coincidencias = DR.results.reduce((n, g) => n + g.rows.length, 0) + DR.done.eliminados;
    const acted = DR.done.rectificados + DR.done.eliminados + DR.done.exportados;
    const soloLectura = selectedGroups().filter((g) => !canEdit(g.list)).reduce((n, g) => n + g.rows.length, 0);
    if (coincidencias && !acted && ['supresion', 'rectificacion', 'oposicion'].includes(s.tipo)
        && !window.confirm(`Encontraste ${plural(coincidencias, 'coincidencia', 'coincidencias')} pero no aplicaste cambios. ¿Terminar la revisión de todos modos?`)) return;
    const body = {
        estado: coincidencias || acted ? 'procesado' : 'sin_coincidencias',
        resumen: { bases_revisadas: DR.searched, coincidencias, ...DR.done, solo_lectura: soloLectura },
    };
    const btn = e.currentTarget;
    try {
        btn.disabled = true;
        const admins = (S.dr.admins ?? []).filter((a) => a.public_key);
        if (DR.annex.size && admins.length) {
            const key = await C.generateSymKey();
            body.anexo = await C.encryptJson(key, { folio: s.folio, revisor: cfg.user_name, filas: [...DR.annex.values()] }, `anexo:${s.folio}:${cfg.user_id}`);
            body.anexo_llaves = Object.fromEntries(await Promise.all(admins.map(async (a) => [a.id, await C.sealForPublicKey(a.public_key, key)])));
        }
        await api(`${cfg.solicitudes_url}/${s.folio}/revision`, { body });
        toast(`Revisión de ${s.folio} registrada.`);
        resetPeople();
        await loadRequests();
        window.location.hash = '#solicitudes';
    } catch (err) {
        toast(err.message);
    } finally {
        btn.disabled = false;
    }
});

/* Administración de solicitudes */
const requestForm = $('[data-request-form]');
$('[data-action="new-request"]').addEventListener('click', () => {
    requestForm.reset();
    $('[data-request-types]').replaceChildren(...Object.entries(cfg.tipos_solicitud).map(([k, v]) => new Option(v, k)));
    $('[data-request-channels]').replaceChildren(...Object.entries(cfg.canales_solicitud).map(([k, v]) => new Option(v, k)));
    field(requestForm, 'recibida_el').value = new Date().toLocaleDateString('sv-SE');
    openPanel('request-new');
});

requestForm.addEventListener('submit', async (e) => {
    e.preventDefault();
    const body = Object.fromEntries(['tipo', 'recibida_el', 'nombre', 'correo', 'rut', 'telefono', 'canal', 'notas'].map((k) => [k, field(requestForm, k).value.trim() || null]));
    if (body.rut && isValidRut(body.rut)) body.rut = formatRut(body.rut);
    const panel = $('[data-panel="request-new"]');
    if (!body.correo && !body.rut && !body.telefono) return status(panel, 'Indica al menos correo, RUT o teléfono del titular.', 'error');
    try {
        const res = await busy(requestForm, 'Registrando…', () => api(cfg.solicitudes_url, { body }));
        closePanels();
        await loadRequests();
        renderRequests();
        toast(`Solicitud ${res.folio} registrada. Se avisó a ${plural(res.revisores, 'persona', 'personas')}.`);
    } catch (err) {
        status(panel, err.message, 'error');
    }
});

const actionForm = $('[data-request-action-form]');
let pendingAction = null;
$('[data-requests-rows]').addEventListener('click', async (e) => {
    const b = e.target.closest('[data-request-action]');
    if (!b) return;
    const s = S.dr.todas.find((x) => x.folio === b.dataset.folio);
    const action = b.dataset.requestAction;
    if (action === 'detail') {
        const row = $(`[data-detail-of="${s.folio}"]`);
        row.hidden = !row.hidden;
    } else if (action === 'certificate') {
        try {
            b.disabled = true;
            await downloadCertificate(s);
        } catch (err) {
            toast(err.message);
        } finally {
            b.disabled = false;
        }
    } else {
        pendingAction = { action, folio: s.folio };
        const extend = action === 'extend';
        $('[data-request-action-title]').textContent = extend ? `Prorrogar ${s.folio}` : `Cerrar ${s.folio}`;
        $('[data-request-action-label]').textContent = extend ? 'Motivo de la prórroga (se informa al titular)' : 'Respuesta entregada al titular';
        $('[data-request-action-help]').textContent = extend
            ? 'La ley permite prorrogar una sola vez, por hasta 30 días corridos, informando el motivo al titular.'
            : `${s.revisiones.some((r) => r.estado === 'pendiente') ? 'Aún hay revisiones pendientes. ' : ''}Descarga el certificado ANTES de cerrar: al cerrar se borra del servidor la copia cifrada de los datos del titular (anexo).`;
        $('[data-request-action-submit]').textContent = extend ? 'Prorrogar' : 'Cerrar solicitud';
        actionForm.reset();
        openPanel('request-action');
    }
});

actionForm.addEventListener('submit', async (e) => {
    e.preventDefault();
    const texto = field(actionForm, 'texto').value.trim();
    const panel = $('[data-panel="request-action"]');
    if (texto.length < 10) return status(panel, 'Escribe al menos 10 caracteres.', 'error');
    const { action, folio } = pendingAction ?? {};
    try {
        await busy(actionForm, 'Guardando…', () => api(`${cfg.solicitudes_url}/${folio}/${action === 'extend' ? 'prorroga' : 'cerrar'}`, { body: action === 'extend' ? { motivo: texto } : { respuesta: texto } }));
        closePanels();
        await loadRequests();
        renderRequests();
        toast(action === 'extend' ? `Plazo de ${folio} prorrogado.` : `Solicitud ${folio} cerrada.`);
    } catch (err) {
        status(panel, err.message, 'error');
    }
});

/** Certificado de atención (PDF) con el anexo de datos del titular, descifrado en este navegador. */
async function downloadCertificate(s) {
    const { anexos } = await api(`${cfg.solicitudes_url}/${s.folio}/anexos`, { method: 'GET' });
    const filas = [];
    const sinLlave = [];
    for (const a of anexos) {
        if (!a.llave) {
            sinLlave.push(a.nombre);
            continue;
        }
        try {
            const key = await C.openSealed(S.privateKey, a.llave);
            const data = await C.decryptJson(key, a.anexo, `anexo:${s.folio}:${a.user_id}`);
            for (const f of data.filas ?? []) for (const [campo, valor] of f.campos ?? []) filas.push([f.base, campo, valor]);
        } catch {
            sinLlave.push(a.nombre);
        }
    }
    const e = cfg.empresa ?? {};
    const tot = (k) => s.revisiones.reduce((n, r) => n + (r.resumen?.[k] ?? 0), 0);
    const pend = s.revisiones.filter((r) => r.estado === 'pendiente');
    const blocks = [
        { h: 'Responsable del tratamiento' },
        { kv: [['Razón social', e.nombre || '—'], ['RUT', e.rut || '—'], ['Domicilio', e.direccion || '—'], ['Encargado/a de datos', e.encargado || '—'], ['Contacto', e.email || '—']] },
        { h: 'Solicitud' },
        { kv: [
            ['Folio', s.folio], ['Derecho ejercido', s.tipo_label], ['Titular', titularText(s.titular)], ['Canal', cfg.canales_solicitud[s.canal] ?? s.canal],
            ['Recibida el', fmtDay(s.recibida_el)], ['Plazo de respuesta', `${fmtDay(s.vence_el)}${s.prorrogada ? ` (prorrogado: ${s.motivo_prorroga || 'sin motivo registrado'})` : ''}`],
            ['Estado', s.estado === 'cerrada' ? `Cerrada${s.cerrada_el ? ` el ${fmtDate(s.cerrada_el)}` : ''}${s.cerrada_por ? ` por ${s.cerrada_por}` : ''}` : 'En curso'],
            ...(s.respuesta ? [['Respuesta al titular', s.respuesta]] : []),
        ] },
        { h: 'Revisión de las bases de datos' },
        { p: 'Las bases de datos internas se guardan cifradas de extremo a extremo: ni el servidor ni el administrador pueden leerlas. Por eso cada persona con acceso al módulo revisó en su propio navegador todas las bases a las que tiene acceso, buscó los registros del titular por correo, RUT, teléfono o nombre y aplicó lo solicitado. El detalle de cada acción queda en la bitácora de auditoría de la plataforma.' },
        { table: {
            header: ['Persona', 'Resultado', 'Bases revisadas', 'Coincidencias', 'Rectificados', 'Eliminados', 'Copias', 'Fecha'],
            widths: [3, 2.4, 1.4, 1.4, 1.4, 1.4, 1.1, 1.8],
            rows: s.revisiones.map((r) => [r.nombre, REVIEW_LABELS[r.estado] ?? r.estado, String(r.resumen?.bases_revisadas ?? '—'), String(r.resumen?.coincidencias ?? '—'), String(r.resumen?.rectificados ?? '—'), String(r.resumen?.eliminados ?? '—'), String(r.resumen?.exportados ?? '—'), r.revisado_el ? fmtDate(r.revisado_el) : '—']),
        } },
        { p: `Totales: ${tot('coincidencias')} coincidencias, ${tot('rectificados')} registros rectificados, ${tot('eliminados')} registros eliminados, ${tot('exportados')} copias entregadas.${tot('solo_lectura') ? ` ${tot('solo_lectura')} registros estaban en bases de solo lectura y se derivaron a su dueño.` : ''}` },
        ...(pend.length ? [{ p: `Revisiones pendientes al emitir este documento: ${pend.map((r) => r.nombre).join(', ')}.` }] : []),
        { p: 'Los registros eliminados no pueden recuperarse desde la plataforma. Las copias de respaldo del proveedor de hosting se sobrescriben según su ciclo de rotación y no se usan para restaurar los datos suprimidos.', small: true },
        { h: 'Anexo: datos del titular tratados por la organización' },
        { p: 'Copia de los datos encontrados, tal como estaban antes de aplicar los cambios. Se entrega al titular en respuesta a su solicitud; la plataforma elimina su copia al cerrar la solicitud.', small: true },
        { table: { header: ['Base de datos', 'Campo', 'Valor'], widths: [2.2, 1.6, 4], rows: filas } },
        ...(sinLlave.length ? [{ p: `No se pudo incluir el anexo de: ${sinLlave.join(', ')} (no fue cifrado para tu cuenta). Pídele que vuelva a terminar su revisión.`, small: true }] : []),
    ];
    const pdf = buildDocPdf({
        title: 'Certificado de atención de solicitud de derechos del titular',
        subtitle: `Ley N° 21.719 de protección de datos personales · ${s.folio} · emitido por ${cfg.user_name} el ${new Date().toLocaleString('es-CL')}`,
        footer: `${e.nombre || ''} · ${s.folio}`,
        blocks,
    });
    download(pdf, `certificado-${s.folio}.pdf`, 'application/pdf');
    try {
        await api(`${cfg.solicitudes_url}/${s.folio}/certificado`, { body: {} });
    } catch {
        /* la descarga ya ocurrió */
    }
}

root.querySelectorAll('[data-action="close"]').forEach((b) => b.addEventListener('click', closePanels));
document.addEventListener('keydown', (e) => {
    if (e.key === 'Escape' && panels.some((p) => !p.hidden)) closePanels();
});

async function fetchKeys() {
    S.keys ??= await api(cfg.keys_url, { method: 'GET' });
    return S.keys;
}

function showLocked() {
    stopAutoLock();
    closePanels();
    Object.assign(S, { ready: false, vaultKey: null, privateKey: null, lists: [], current: null, records: [] });
    resetPeople();
    S.selected.clear();
    $('[data-records]').replaceChildren();
    $('[data-lists]').replaceChildren();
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
    await loadLists();
    await loadRequests();
    S.ready = true;
    await route();
    if (cfg.academia) await academia();
}

/* ───────── Academia Efecto Educativo: cambios recibidos (solo la responsable) ───────── */

async function academia() {
    const note = $('[data-academia-note]');
    const mostrar = (texto, tipo = 'info') => {
        note.textContent = texto;
        note.dataset.kind = tipo;
        note.hidden = !texto;
    };
    try {
        const r = await incorporarAcademia({
            api, C, L, S, cfg,
            recargarListas: loadLists,
            avance: (t) => mostrar(t),
        });
        const texto = resumenAcademia(r);
        mostrar(texto, r.fallidos || r.sinLlave ? 'warn' : 'ok');
        if (r.incorporados) {
            await reloadCurrent();
            toast(texto);
        }
    } catch (err) {
        mostrar(`No se pudieron incorporar los cambios de la Academia: ${err.message}. Se reintentará la próxima vez que abras Bases de datos.`, 'warn');
    }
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
