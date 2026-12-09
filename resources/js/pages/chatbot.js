import * as H from '../data/ayuda.js';
import { api } from '../lib/http.js';
import { renderAnswer } from '../lib/ayuda-render.js';
import { busy, readConfig, status } from '../lib/ui.js';

/*
 * Administración → ChatBot: banco de preguntas del asistente (crear, editar, ocultar, eliminar), preguntas sin
 * respuesta, prueba "ver como" un perfil, exportar e importar. Los textos se insertan con textContent.
 */
const root = document.getElementById('chatbot');
const cfg = readConfig(root);
const $ = (sel, el = root) => el.querySelector(sel);
const $$ = (sel, el = root) => [...el.querySelectorAll(sel)];
const field = (form, name) => form.elements.namedItem(name);
const el = (tag, props = {}, ...children) => {
    const n = Object.assign(document.createElement(tag), props);
    for (const c of children) if (c !== null && c !== undefined && c !== false) n.append(c);
    return n;
};
const API = '/api/admin/ayuda';
const S = { articles: [], pending: [], editing: null, pendiente: null };
const form = $('[data-article-form]');
const panel = $('[data-panel="article"]');
let toastTimer;
let returnFocus = null;

function toast(message) {
    const t = $('[data-toast]');
    t.textContent = message;
    t.hidden = false;
    clearTimeout(toastTimer);
    toastTimer = setTimeout(() => (t.hidden = true), 5000);
}
const errMsg = (err) => err?.message ?? 'No se pudo completar la operación.';
const fmt = (iso) => (iso ? new Date(iso).toLocaleString('es-CL', { day: '2-digit', month: '2-digit', year: 'numeric', hour: '2-digit', minute: '2-digit' }) : '—');
const perfilNames = (list) => (list ?? []).map((p) => cfg.perfiles[p] ?? p).join(', ');

function checkboxes(container, entries, name, checked = []) {
    container.replaceChildren(...entries.map(([k, label]) => el('label', { className: 'check chip-check' },
        el('input', { type: 'checkbox', name, value: k, checked: checked.includes(k) }), el('span', { textContent: ` ${label}` }))));
}

async function load() {
    const st = await api(API, { method: 'GET' });
    S.articles = st.articulos;
    S.pending = st.pendientes;
    renderCounts();
    route();
}

function renderCounts() {
    $('[data-count="articles"]').textContent = S.articles.length;
    const p = $('[data-count="pending"]');
    p.textContent = S.pending.length;
    p.hidden = !S.pending.length;
}

/* ───────── preguntas ───────── */

function filtered() {
    const q = H.normalize($('[data-filter="q"]').value);
    const cat = $('[data-filter="categoria"]').value;
    const perfil = $('[data-filter="perfil"]').value;
    return S.articles.filter((a) => (!cat || a.categoria === cat) && (!perfil || a.perfiles.includes(perfil))
        && (!q || H.normalize(`${a.titulo} ${a.variantes.join(' ')} ${a.respuesta}`).includes(q)));
}

function renderArticles() {
    const cats = [...new Set([...cfg.categorias, ...S.articles.map((a) => a.categoria)])];
    const sel = $('[data-filter="categoria"]');
    const keep = sel.value;
    sel.replaceChildren(new Option('Todas las categorías', ''), ...cats.map((c) => new Option(c, c)));
    sel.value = keep;
    $('#chatbot-categorias').replaceChildren(...cats.map((c) => el('option', { value: c })));

    const rows = filtered();
    let lastCat = null;
    const trs = [];
    for (const a of rows) {
        if (a.categoria !== lastCat) {
            lastCat = a.categoria;
            trs.push(el('tr', { className: 'group-row' }, el('th', { colSpan: 6, scope: 'colgroup', textContent: a.categoria })));
        }
        const votes = a.util + a.no_util;
        const tr = el('tr', { tabIndex: 0, className: a.activo ? '' : 'muted' },
            el('td', {}, el('strong', { textContent: a.titulo }), a.variantes.length ? el('br') : null,
                a.variantes.length ? el('span', { className: 'muted small', textContent: a.variantes.slice(0, 3).join(' · ') }) : null),
            el('td', { textContent: perfilNames(a.perfiles) }),
            el('td', { textContent: a.modulo ? (cfg.modulos[a.modulo] ?? a.modulo) : '—' }),
            el('td', { className: 'num', textContent: a.consultas }),
            el('td', { className: `num${votes && a.no_util > a.util ? ' warn' : ''}`, textContent: votes ? `${Math.round((a.util / votes) * 100)} % de ${votes}` : '—' }),
            el('td', { textContent: a.activo ? (a.editado_at ? 'Activa · editada' : 'Activa') : 'Oculta' }));
        tr.addEventListener('click', () => openArticle(a));
        tr.addEventListener('keydown', (e) => e.key === 'Enter' && openArticle(a));
        trs.push(tr);
    }
    $('[data-rows]').replaceChildren(...trs);
    $('[data-empty]').hidden = rows.length > 0;
}

function openArticle(a, preset = {}) {
    returnFocus = document.activeElement;
    S.editing = a ?? null;
    S.pendiente = preset.pendiente ?? null;
    const v = { titulo: '', variantes: [], respuesta: '', categoria: '', modulo: '', orden: 100, activo: true, perfiles: ['todos'], ...(a ?? {}), ...preset };
    $('[data-article-title]').textContent = a ? 'Editar pregunta' : 'Nueva pregunta';
    field(form, 'titulo').value = v.titulo;
    field(form, 'variantes').value = (v.variantes ?? []).join('\n');
    field(form, 'respuesta').value = v.respuesta;
    field(form, 'categoria').value = v.categoria;
    field(form, 'modulo').value = v.modulo ?? '';
    field(form, 'orden').value = v.orden ?? 100;
    field(form, 'activo').checked = v.activo !== false;
    checkboxes($('[data-article-perfiles]'), Object.entries(cfg.perfiles), 'perfiles', v.perfiles);
    $('[data-action="delete"]').hidden = !a;
    $('[data-article-stats]').textContent = a ? `Se mostró ${a.consultas} ${a.consultas === 1 ? 'vez' : 'veces'} · le sirvió a ${a.util}, no le sirvió a ${a.no_util}${a.clave ? ' · del banco inicial' : ''}${a.editado_at ? ` · editada el ${fmt(a.editado_at)}` : ''}.` : '';
    status(form, '');
    preview();
    panel.hidden = false;
    field(form, 'titulo').focus();
}

function closeArticle() {
    panel.hidden = true;
    S.editing = null;
    S.pendiente = null;
    if (returnFocus?.isConnected) returnFocus.focus();
}

function preview() {
    const box = $('[data-article-preview]');
    box.replaceChildren(el('p', { className: 'ayuda-title', textContent: field(form, 'titulo').value || 'Pregunta' }), el('div', { className: 'ayuda-answer' }, renderAnswer(field(form, 'respuesta').value)));
}

function readForm() {
    return {
        titulo: field(form, 'titulo').value.trim(),
        variantes: field(form, 'variantes').value.split('\n').map((x) => x.trim()).filter(Boolean),
        respuesta: field(form, 'respuesta').value.trim(),
        categoria: field(form, 'categoria').value.trim(),
        modulo: field(form, 'modulo').value || null,
        orden: Number(field(form, 'orden').value) || 100,
        activo: field(form, 'activo').checked,
        perfiles: $$('[data-article-perfiles] input:checked').map((i) => i.value),
    };
}

form.addEventListener('input', (e) => {
    if (['titulo', 'respuesta'].includes(e.target.name)) preview();
});
form.addEventListener('submit', async (e) => {
    e.preventDefault();
    const body = readForm();
    if (!body.titulo || !body.respuesta || !body.categoria) return status(form, 'Completa la pregunta, la respuesta y la categoría.', 'error');
    if (!body.perfiles.length) return status(form, 'Elige al menos un perfil.', 'error');
    try {
        await busy(form, 'Guardando…', async () => {
            const res = S.editing
                ? await api(`${API}/${S.editing.id}`, { method: 'PUT', body })
                : await api(API, { body: { ...body, pendiente: S.pendiente } });
            if (S.editing) Object.assign(S.editing, res.articulo);
            else S.articles.push(res.articulo);
            if (S.pendiente) S.pending = S.pending.filter((p) => p.id !== S.pendiente);
        });
        closeArticle();
        renderCounts();
        route();
        toast('Pregunta guardada: el asistente la usa desde ahora.');
    } catch (err) {
        status(form, errMsg(err), 'error');
    }
});
$('[data-action="delete"]').addEventListener('click', async () => {
    const a = S.editing;
    if (!a || !window.confirm(`¿Eliminar «${a.titulo}»? Si solo quieres que no se vea, desmarca "Activa".`)) return;
    try {
        await api(`${API}/${a.id}`, { method: 'DELETE' });
        S.articles = S.articles.filter((x) => x !== a);
        closeArticle();
        renderCounts();
        route();
        toast('Pregunta eliminada.');
    } catch (err) {
        status(form, errMsg(err), 'error');
    }
});
$$('[data-action="close"]').forEach((b) => b.addEventListener('click', closeArticle));
$('[data-action="new"]').addEventListener('click', () => openArticle(null));
$$('[data-filter]').forEach((i) => i.addEventListener(i.tagName === 'INPUT' ? 'input' : 'change', renderArticles));

$('[data-import]').addEventListener('change', async (e) => {
    const file = e.target.files?.[0];
    e.target.value = '';
    if (!file) return;
    try {
        const json = JSON.parse(await file.text());
        const articulos = Array.isArray(json) ? json : json.articulos;
        if (!Array.isArray(articulos) || !articulos.length) throw new Error('El archivo no tiene preguntas.');
        if (!window.confirm(`¿Importar ${articulos.length} preguntas? Las que tengan la misma clave o el mismo título se actualizan.`)) return;
        const r = await api(`${API}/importar`, { body: { articulos } });
        await load();
        toast(`Importadas: ${r.nuevas} nuevas y ${r.actualizadas} actualizadas.`);
    } catch (err) {
        toast(`No se pudo importar: ${errMsg(err)}`);
    }
});

/* ───────── sin respuesta ───────── */

function renderPending() {
    $('[data-retention]').textContent = cfg.conservar_dias;
    $('[data-pending-rows]').replaceChildren(...S.pending.map((p) => el('tr', {},
        el('td', { textContent: p.texto }),
        el('td', { className: 'num', textContent: p.veces }),
        el('td', { className: 'small', textContent: p.perfiles || '—' }),
        el('td', { className: 'small', textContent: p.pagina || '—' }),
        el('td', { className: 'small', textContent: fmt(p.updated_at) }),
        el('td', { className: 'actions' },
            el('button', { type: 'button', className: 'btn small', textContent: 'Crear respuesta', onclick: () => {
                const texto = p.texto.replace(/^\[No sirvió\]\s*/, '');
                const existing = p.texto.startsWith('[No sirvió]') ? S.articles.find((a) => a.titulo === texto) : null;
                if (existing) return openArticle(existing);
                openArticle(null, { titulo: texto.charAt(0).toUpperCase() + texto.slice(1), variantes: [texto], pendiente: p.id });
            } }),
            el('button', { type: 'button', className: 'btn small secondary', textContent: 'Resuelta', title: 'Ya se respondió con otra pregunta', onclick: async (e) => {
                e.currentTarget.disabled = true;
                await api(`${API}/pendientes/${p.id}/resolver`, { body: {} }).catch((err) => toast(errMsg(err)));
                S.pending = S.pending.filter((x) => x !== p);
                renderCounts();
                renderPending();
            } }),
            el('button', { type: 'button', className: 'btn small secondary', textContent: 'Descartar', onclick: async (e) => {
                e.currentTarget.disabled = true;
                await api(`${API}/pendientes/${p.id}`, { method: 'DELETE' }).catch((err) => toast(errMsg(err)));
                S.pending = S.pending.filter((x) => x !== p);
                renderCounts();
                renderPending();
            } })),
    )));
    $('[data-pending-table]').hidden = !S.pending.length;
    $('[data-pending-empty]').hidden = !!S.pending.length;
}

/* ───────── probar como un perfil ───────── */

function visibleFor(perfiles, modulos) {
    return S.articles.filter((a) => a.activo && a.perfiles.some((p) => perfiles.includes(p)) && (!a.modulo || modulos.includes(a.modulo)));
}

function testState() {
    const perfiles = $$('[data-test-perfiles] input:checked').map((i) => i.value);
    const modulos = $$('[data-test-modulos] input:checked').map((i) => i.value);
    const list = visibleFor(perfiles, modulos);
    $('[data-test-count]').textContent = `Esta persona vería ${list.length} de ${S.articles.length} preguntas.`;
    return list;
}

$('[data-test-form]').addEventListener('submit', (e) => {
    e.preventDefault();
    const q = e.target.elements.namedItem('q').value.trim();
    if (!q) return;
    const r = H.search(H.buildIndex(testState()), q);
    const box = $('[data-test-result]');
    box.hidden = false;
    if (r.mejor) {
        box.replaceChildren(el('p', { className: 'muted small', textContent: `Coincidencia: ${Math.round(r.puntaje * 100)} %` }),
            el('p', { className: 'ayuda-title', textContent: r.mejor.titulo }), el('div', { className: 'ayuda-answer' }, renderAnswer(r.mejor.respuesta)),
            r.relacionadas.length ? el('p', { className: 'muted small', textContent: `También sugeriría: ${r.relacionadas.map((a) => a.titulo).join(' · ')}` }) : null,
            el('button', { type: 'button', className: 'btn small secondary', textContent: 'Editar esta respuesta', onclick: () => openArticle(r.mejor) }));
    } else {
        box.replaceChildren(el('p', { textContent: 'Sin respuesta: el asistente diría que no la encontró y la dejaría en "Sin respuesta".' }),
            r.relacionadas.length ? el('p', { className: 'muted small', textContent: `Sugeriría: ${r.relacionadas.map((a) => a.titulo).join(' · ')}` }) : null,
            el('button', { type: 'button', className: 'btn small', textContent: 'Crear respuesta para esto', onclick: () => openArticle(null, { titulo: q.charAt(0).toUpperCase() + q.slice(1), variantes: [q] }) }));
    }
});

/* ───────── navegación ───────── */

function route() {
    const hash = location.hash.replace('#', '');
    const view = hash === 'pendientes' ? 'pending' : hash === 'probar' ? 'test' : 'articles';
    $$('[data-tab-link]').forEach((a) => a.classList.toggle('active', a.dataset.tabLink === view));
    $$('[data-view]').forEach((v) => (v.hidden = v.dataset.view !== view));
    if (view === 'pending') renderPending();
    else if (view === 'test') testState();
    else renderArticles();
}

function setup() {
    $('[data-filter="perfil"]').append(...Object.entries(cfg.perfiles).map(([k, v]) => new Option(v, k)));
    field(form, 'modulo').append(...Object.entries(cfg.modulos).map(([k, v]) => new Option(v, k)));
    checkboxes($('[data-test-perfiles]'), Object.entries(cfg.perfiles), 'tp', ['todos']);
    checkboxes($('[data-test-modulos]'), Object.entries(cfg.modulos), 'tm', ['claves', 'calendario', 'listas']);
    $('[data-test-perfiles]').addEventListener('change', testState);
    $('[data-test-modulos]').addEventListener('change', testState);
}

window.addEventListener('hashchange', route);
document.addEventListener('keydown', (e) => {
    if (e.key === 'Escape' && !panel.hidden) closeArticle();
});
setup();
load().catch((err) => toast(`No se pudo cargar el ChatBot: ${errMsg(err)}`));
