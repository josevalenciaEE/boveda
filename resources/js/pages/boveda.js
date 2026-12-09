import * as C from '../crypto/vault-crypto.js';
import { api } from '../lib/http.js';
import { clearVaultKey, loadVaultKey, startAutoLock, storeVaultKey } from '../lib/session-keys.js';
import { busy, readConfig, status } from '../lib/ui.js';

/*
 * Bóveda: todo se descifra y cifra aquí. Al servidor solo viajan sobres cifrados.
 * Los datos descifrados se insertan con textContent (nunca innerHTML) y se borran del DOM al bloquear.
 */

const root = document.getElementById('boveda');
const cfg = readConfig(root);
const $ = (sel, el = root) => el.querySelector(sel);
const $$ = (sel, el = root) => [...el.querySelectorAll(sel)];
const field = (form, name) => form.elements.namedItem(name);

const lockedForm = $('[data-state="locked"]');
const unlockedView = $('[data-state="unlocked"]');
const lockBtn = document.querySelector('[data-action="lock"]');
const itemsEl = $('[data-items]');
const searchEl = $('[data-search]');
const editorPanel = $('[data-panel="editor"]');
const editor = $('[data-editor]');
const detailPanel = $('[data-panel="detail"]');
const detail = $('[data-detail]');
const sharePanel = $('[data-panel="share"]');
const shareForm = $('[data-share-form]');
const pageTitle = document.querySelector('[data-page-title]');

const API = '/api/boveda';
const COMMENT_PREVIEW = 140; // caracteres antes de ofrecer "Ver más"
const DOTS = '••••••••';
const state = { vaultKey: null, privateKey: null, keys: null, items: [], recipients: null, editing: null, sharing: null, detail: null, filter: 'todos' };
let stopAutoLock = () => {};
let clipTimer;
let toastTimer;
let returnFocus = null;

/* ───────── utilidades ───────── */

const isSafeUrl = (u) => /^https?:\/\//i.test(u || '');
const findItem = (uuid) => state.items.find((i) => i.uuid === uuid);

function toast(message) {
    const el = $('[data-toast]');
    el.textContent = message;
    el.hidden = false;
    clearTimeout(toastTimer);
    toastTimer = setTimeout(() => (el.hidden = true), 4000);
}

async function copy(text, what) {
    try {
        await navigator.clipboard.writeText(text);
        toast(`${what} copiado. Se borrará del portapapeles en 30 segundos.`);
        clearTimeout(clipTimer);
        clipTimer = setTimeout(() => navigator.clipboard.writeText('').catch(() => {}), 30_000);
    } catch {
        toast('No se pudo copiar. Muestra el dato y selecciónalo manualmente.');
    }
}

function setPressed(btn, on, labelOn, labelOff) {
    btn.setAttribute('aria-pressed', String(on));
    btn.title = on ? labelOn : labelOff;
    btn.querySelector('use')?.setAttribute('href', on ? '#i-eye-off' : '#i-eye');
    const sr = btn.querySelector('.sr');
    if (sr) sr.textContent = btn.title;
}

async function fetchKeys() {
    state.keys ??= await api(cfg.keys_url, { method: 'GET' });
    return state.keys;
}

function formatDate(iso) {
    if (!iso) return '—';
    try {
        return new Date(iso).toLocaleString('es-CL', { dateStyle: 'medium', timeStyle: 'short' });
    } catch {
        return iso;
    }
}

/* ───────── paneles ───────── */

function openPanel(panel) {
    returnFocus = document.activeElement;
    panel.hidden = false;
}

function closePanels() {
    for (const p of [editorPanel, detailPanel, sharePanel]) p.hidden = true;
    editor.reset();
    clearDetail();
    state.editing = state.sharing = state.detail = null;
    if (returnFocus?.isConnected) returnFocus.focus();
    returnFocus = null;
}

/* ───────── bloqueo ───────── */

function showLocked() {
    stopAutoLock();
    for (const p of [editorPanel, detailPanel, sharePanel]) p.hidden = true;
    editor.reset();
    clearDetail();
    Object.assign(state, { vaultKey: null, privateKey: null, items: [], editing: null, sharing: null, detail: null });
    itemsEl.replaceChildren();
    unlockedView.hidden = true;
    lockedForm.hidden = false;
    lockBtn.hidden = true;
    field(lockedForm, 'password').focus();
}

async function showUnlocked() {
    await fetchKeys();
    lockedForm.hidden = true;
    unlockedView.hidden = false;
    lockBtn.hidden = false;
    stopAutoLock = startAutoLock(cfg.auto_lock_minutes, showLocked);
    await loadItems();
}

/* ───────── productos ───────── */

async function decryptItem(raw) {
    const it = { ...raw, data: null, itemKey: null, error: false };
    try {
        it.itemKey = raw.permission === 'owner'
            ? await C.openOwnerKey(state.vaultKey, state.privateKey, raw.uuid, raw.owner_key)
            : await C.openSharedItemKey(state.privateKey, raw.sealed_key);
        it.data = await C.readItem(it.itemKey, raw.uuid, raw.ciphertext);
    } catch {
        it.error = true;
    }
    return it;
}

async function loadItems() {
    const res = await api(`${API}/items`, { method: 'GET' });
    state.items = await Promise.all(res.items.map(decryptItem));
    render();
    await normalizeTransferred();
}

/** Productos recibidos por transferencia: su llave llega sellada; se re-envuelve con la bóveda propia una vez. */
async function normalizeTransferred() {
    const pending = state.items.filter((it) => it.permission === 'owner' && !it.error && !C.isWrappedOwnerKey(it.owner_key));
    if (!pending.length) return;
    for (const it of pending) {
        try {
            const owner_key = await C.wrapOwnItemKey(state.vaultKey, it.uuid, it.itemKey);
            await api(`${API}/items/${it.uuid}/llave`, { method: 'PUT', body: { owner_key } });
            it.owner_key = owner_key;
        } catch {
            /* se reintenta la próxima vez que se abra la bóveda */
        }
    }
    toast(`Recibiste ${pending.length} producto(s) transferido(s); ya son parte de tu bóveda.`);
}

function matches(it, q) {
    if (state.filter === 'compartidos' && it.permission === 'owner') return false;
    if (!q) return true;
    if (!it.data) return false;
    return [it.data.producto, it.data.usuario, it.data.url, it.data.comentario, it.owner_name].some((v) => (v || '').toLowerCase().includes(q));
}

function applyFilterFromHash() {
    state.filter = window.location.hash === '#compartidos' ? 'compartidos' : 'todos';
    const title = state.filter === 'compartidos' ? 'Compartidas conmigo' : 'Mis claves de aplicación';
    if (pageTitle) pageTitle.textContent = title;
    document.querySelectorAll('[data-nav]').forEach((a) => a.classList.toggle('active', a.dataset.nav === state.filter));
    $$('[data-action="new"]').forEach((b) => (b.hidden = state.filter === 'compartidos' && b.closest('[data-empty]') !== null));
}

function render() {
    const q = searchEl.value.trim().toLowerCase();
    const tpl = $('#item-template');
    const list = state.items
        .filter((it) => matches(it, q))
        .sort((a, b) => (a.data?.producto || '').localeCompare(b.data?.producto || '', 'es', { sensitivity: 'base' }));
    itemsEl.replaceChildren(...list.map((it) => renderRow(it, tpl)));

    const own = state.items.filter((i) => i.permission === 'owner').length;
    const shared = state.items.length - own;
    const visibleTotal = state.filter === 'compartidos' ? shared : state.items.length;
    $('[data-count]').textContent = visibleTotal
        ? (state.filter === 'compartidos'
            ? `${shared} producto(s) compartido(s) contigo`
            : `${state.items.length} producto(s): ${own} propio(s) y ${shared} compartido(s) contigo`) + (q ? ` · ${list.length} coinciden con la búsqueda` : '')
        : '';

    const empty = visibleTotal === 0;
    $('[data-empty]').hidden = !empty;
    $('[data-table]').hidden = empty;
    $('[data-empty-title]').textContent = state.filter === 'compartidos' ? 'Nadie ha compartido claves contigo' : 'Aún no tienes claves de aplicación';
    $('[data-empty-text]').textContent = state.filter === 'compartidos'
        ? 'Cuando alguien comparta un producto contigo, aparecerá aquí.'
        : 'Agrega tu primer producto, por ejemplo Zoom, con su usuario, contraseña y comentarios.';
    $('[data-empty] [data-action="new"]').hidden = state.filter === 'compartidos';
}

/** Rellena los campos comunes de una fila o de la ficha completa. */
function fillCommon(el, it) {
    const f = (n) => el.querySelector(`[data-f="${n}"]`);
    const act = (n) => el.querySelector(`[data-act="${n}"]`);
    const owner = it.permission === 'owner';
    const d = it.data;

    f('producto').textContent = d.producto;
    f('usuario').textContent = d.usuario || '—';
    f('usuario').classList.toggle('empty-cell', !d.usuario);
    act('copy-user').hidden = !d.usuario;
    const pass = f('contrasena');
    pass.textContent = d.contrasena ? DOTS : '—';
    pass.classList.toggle('empty-cell', !d.contrasena);
    act('toggle').hidden = act('copy-pass').hidden = !d.contrasena;
    setPressed(act('toggle'), false, 'Ocultar contraseña', 'Mostrar contraseña');

    const a = f('url');
    a.textContent = d.url || '';
    a.removeAttribute('href');
    if (isSafeUrl(d.url)) a.href = d.url; // nunca enlaces javascript: u otros esquemas
    a.hidden = !d.url;
    const urlRow = el.querySelector('[data-row="url"]');
    if (urlRow) urlRow.hidden = !d.url;

    const badge = f('badge');
    badge.hidden = true;
    badge.classList.remove('brand');
    if (owner && it.shares?.length) {
        badge.hidden = false;
        badge.classList.add('brand');
        badge.textContent = `Compartido con ${it.shares.length}`;
    } else if (!owner) {
        badge.hidden = false;
        badge.textContent = `De ${it.owner_name} · ${it.permission === 'edit' ? 'puedes editar' : 'solo lectura'}`;
    }

    act('edit').hidden = !(owner || it.permission === 'edit');
    act('share').hidden = !owner;
    act('delete').hidden = !owner;
}

function renderRow(it, tpl) {
    const el = tpl.content.firstElementChild.cloneNode(true);
    el.dataset.uuid = it.uuid;
    const f = (n) => el.querySelector(`[data-f="${n}"]`);

    if (it.error) {
        el.classList.add('broken');
        f('producto').textContent = 'No se pudo descifrar este producto';
        f('initial').textContent = '!';
        el.querySelectorAll('[data-act]').forEach((b) => (b.hidden = !(b.dataset.act === 'delete' && it.permission === 'owner')));
        f('url').hidden = true;
        return el;
    }

    fillCommon(el, it);
    if (it.permission !== 'owner') el.classList.add('shared');
    f('initial').textContent = (it.data.producto.trim()[0] || '?').toUpperCase();

    const comment = it.data.comentario || '';
    f('comentario').textContent = comment || '—';
    f('comentario').classList.toggle('empty-cell', !comment);
    el.querySelector('[data-more]').hidden = !(comment.length > COMMENT_PREVIEW || comment.split('\n').length > 2);
    return el;
}

function clearDetail() {
    detail.dataset.uuid = '';
    ['producto', 'usuario', 'contrasena', 'url', 'comentario-full', 'access', 'updated'].forEach((n) => {
        const el = detail.querySelector(`[data-f="${n}"]`);
        if (el) el.textContent = '';
    });
}

function openDetail(it) {
    if (it.error) return;
    for (const p of [editorPanel, sharePanel]) p.hidden = true;
    state.detail = it;
    detail.dataset.uuid = it.uuid;
    fillCommon(detail, it);
    detail.querySelector('[data-f="comentario-full"]').textContent = it.data.comentario || 'Sin comentarios.';
    detail.querySelector('[data-f="access"]').textContent = it.permission === 'owner'
        ? (it.shares?.length ? `Tuyo · compartido con ${it.shares.map((s) => s.name).join(', ')}` : 'Tuyo · no compartido')
        : `Compartido por ${it.owner_name} · ${it.permission === 'edit' ? 'puedes editar' : 'solo lectura'}`;
    detail.querySelector('[data-f="updated"]').textContent = formatDate(it.updated_at);
    openPanel(detailPanel);
    detail.querySelector('[data-action="close"]').focus();
}

/* Acciones de filas y de la ficha (misma lógica para ambas) */
async function onItemAction(e) {
    const btn = e.target.closest('[data-act]');
    if (!btn) return;
    const holder = btn.closest('[data-uuid]');
    const it = findItem(holder?.dataset.uuid);
    if (!it || it.error && btn.dataset.act !== 'delete') return;

    switch (btn.dataset.act) {
        case 'toggle': {
            const span = holder.querySelector('[data-f="contrasena"]');
            const show = btn.getAttribute('aria-pressed') !== 'true';
            span.textContent = show ? it.data.contrasena : DOTS;
            setPressed(btn, show, 'Ocultar contraseña', 'Mostrar contraseña');
            break;
        }
        case 'copy-user':
            return copy(it.data.usuario, 'Usuario');
        case 'copy-pass':
            return copy(it.data.contrasena, 'Contraseña');
        case 'more':
            return openDetail(it);
        case 'edit':
            return openEditor(it);
        case 'share':
            return openShare(it);
        case 'delete': {
            const name = it.data?.producto || 'este producto';
            const extra = it.shares?.length ? ` También dejará de estar disponible para ${it.shares.length} persona(s).` : '';
            if (!window.confirm(`¿Eliminar «${name}»? No se puede deshacer.${extra}`)) return;
            try {
                await api(`${API}/items/${it.uuid}`, { method: 'DELETE' });
                state.items = state.items.filter((i) => i.uuid !== it.uuid);
                if (!detailPanel.hidden) closePanels();
                render();
                toast('Producto eliminado.');
            } catch (err) {
                toast(err.message);
            }
        }
    }
}

itemsEl.addEventListener('click', onItemAction);
detail.addEventListener('click', onItemAction);
searchEl.addEventListener('input', render);
window.addEventListener('hashchange', () => {
    applyFilterFromHash();
    if (state.vaultKey) render();
});

/* ───────── editor ───────── */

function updateCommentCount() {
    const n = field(editor, 'comentario').value.length;
    $('[data-comment-count]').textContent = `${n.toLocaleString('es-CL')} / 20.000`;
}

function openEditor(it = null) {
    const fromDetail = !detailPanel.hidden;
    for (const p of [detailPanel, sharePanel]) p.hidden = true;
    editor.reset();
    state.editing = it;
    status(editor, '');
    $('[data-editor-title]').textContent = it ? `Editar «${it.data.producto}»` : 'Nuevo producto';
    $('[data-editor-note]').textContent = !it
        ? 'Todo lo que escribas se cifra en este navegador antes de guardarse.'
        : it.permission !== 'owner'
            ? `Producto de ${it.owner_name}: tus cambios los verán todas las personas con acceso.`
            : it.shares?.length ? `Los cambios los verán también las ${it.shares.length} persona(s) con quienes lo compartes.` : '';
    for (const k of C.ITEM_FIELDS) field(editor, k).value = it ? it.data[k] || '' : '';
    field(editor, 'contrasena').type = 'password';
    setPressed($('[data-action="toggle-editor-pass"]'), false, 'Ocultar contraseña', 'Mostrar contraseña');
    updateCommentCount();
    if (!fromDetail) returnFocus = document.activeElement;
    editorPanel.hidden = false;
    field(editor, 'producto').focus();
}

$$('[data-action="new"]').forEach((b) => b.addEventListener('click', () => openEditor()));
field(editor, 'comentario').addEventListener('input', updateCommentCount);

$('[data-action="toggle-editor-pass"]').addEventListener('click', (e) => {
    const input = field(editor, 'contrasena');
    const show = input.type === 'password';
    input.type = show ? 'text' : 'password';
    setPressed(e.currentTarget, show, 'Ocultar contraseña', 'Mostrar contraseña');
});

$('[data-action="generate"]').addEventListener('click', () => {
    const input = field(editor, 'contrasena');
    input.value = C.generatePassword(20);
    input.type = 'text';
    setPressed($('[data-action="toggle-editor-pass"]'), true, 'Ocultar contraseña', 'Mostrar contraseña');
});

editor.addEventListener('submit', async (e) => {
    e.preventDefault();
    const data = Object.fromEntries(C.ITEM_FIELDS.map((k) => [k, field(editor, k).value]));
    data.producto = data.producto.trim();
    data.url = data.url.trim();
    if (!data.producto) return status(editor, 'Escribe el nombre del producto.', 'error');
    if (data.url && !isSafeUrl(data.url)) return status(editor, 'La dirección web debe comenzar con https:// o http://', 'error');

    const it = state.editing;
    try {
        await busy(editor, 'Cifrando y guardando…', async () => {
            if (!it) {
                const { payload } = await C.createItem(state.vaultKey, crypto.randomUUID(), data);
                await api(`${API}/items`, { body: payload });
            } else {
                const ciphertext = await C.updateItem(it.itemKey, it.uuid, data);
                await api(`${API}/items/${it.uuid}`, { method: 'PUT', body: { ciphertext, revision: it.revision } });
            }
        });
        closePanels();
        await loadItems();
        toast(it ? 'Cambios guardados.' : 'Producto guardado.');
    } catch (err) {
        if (err.data?.conflict) {
            closePanels();
            await loadItems();
            toast(err.message);
            return;
        }
        status(editor, err.message, 'error');
    }
});

/* ───────── compartir ───────── */

async function openShare(it) {
    for (const p of [editorPanel, detailPanel]) p.hidden = true;
    state.sharing = it;
    status(sharePanel, '');
    $('[data-share-title]').textContent = it.data.producto;
    try {
        state.recipients ??= (await api(`${API}/destinatarios?modulo=claves`, { method: 'GET' })).recipients;
    } catch (err) {
        return toast(err.message);
    }
    renderShares();
    if (sharePanel.hidden) openPanel(sharePanel);
    field(shareForm, 'user_id').focus();
}

function renderShares() {
    const it = state.sharing;
    const tpl = $('#share-row-template');
    const rows = (it.shares || []).map((s) => {
        const li = tpl.content.firstElementChild.cloneNode(true);
        li.dataset.userId = s.user_id;
        li.querySelector('[data-f="name"]').textContent = s.name;
        li.querySelector('[data-f="email"]').textContent = s.email + (s.active ? '' : ' · cuenta suspendida');
        li.querySelector('[data-f="permission"]').textContent = s.permission === 'edit' ? 'Ver y editar' : 'Solo ver';
        return li;
    });
    $('[data-share-list]').replaceChildren(...rows);
    $('[data-share-empty]').hidden = rows.length > 0;

    const shared = new Set((it.shares || []).map((s) => s.user_id));
    const select = field(shareForm, 'user_id');
    const opts = [new Option(state.recipients.length ? 'Elige una persona…' : 'No hay otras cuentas activas', '')];
    for (const r of state.recipients) {
        opts.push(new Option(`${r.name} (${r.email})${shared.has(r.user_id) ? ' — ya tiene acceso: cambiar permiso' : ''}`, String(r.user_id)));
    }
    select.replaceChildren(...opts);
    $('[data-recipient-fp]').textContent = '—';
}

field(shareForm, 'user_id').addEventListener('change', async (e) => {
    const r = state.recipients.find((x) => String(x.user_id) === e.target.value);
    $('[data-recipient-fp]').textContent = r ? await C.fingerprint(r.public_key) : '—';
});

shareForm.addEventListener('submit', async (e) => {
    e.preventDefault();
    const it = state.sharing;
    const r = state.recipients.find((x) => String(x.user_id) === field(shareForm, 'user_id').value);
    if (!r) return status(sharePanel, 'Elige una persona.', 'error');
    const permission = field(shareForm, 'permission').value;
    try {
        await busy(shareForm, 'Compartiendo…', async () => {
            const sealed_key = await C.shareItemKey(it.itemKey, r.public_key);
            await api(`${API}/items/${it.uuid}/compartir`, { body: { user_id: r.user_id, sealed_key, permission } });
        });
        await reloadSharing(it.uuid);
        status(sharePanel, `Listo: ${r.name} ya tiene acceso (${permission === 'edit' ? 'ver y editar' : 'solo ver'}).`, 'ok');
    } catch (err) {
        status(sharePanel, err.message, 'error');
    }
});

$('[data-share-list]').addEventListener('click', async (e) => {
    const btn = e.target.closest('[data-act="revoke"]');
    if (!btn) return;
    const it = state.sharing;
    const userId = Number(btn.closest('[data-user-id]').dataset.userId);
    const target = it.shares.find((s) => s.user_id === userId);
    if (!window.confirm(`¿Quitar el acceso de ${target.name}? Se cambiará la llave del producto para que no pueda leer versiones futuras.`)) return;

    try {
        btn.disabled = true;
        // rotación: llave nueva para el dueño y para quienes conservan acceso
        const remaining = Object.fromEntries(it.shares.filter((s) => s.user_id !== userId).map((s) => [s.user_id, s.public_key]));
        const { payload } = await C.rotateItem(state.vaultKey, it.uuid, it.data, remaining);
        await api(`${API}/items/${it.uuid}/revocar`, {
            body: { user_id: userId, ciphertext: payload.ciphertext, owner_key: payload.owner_key, shares: payload.shares, revision: it.revision },
        });
        await reloadSharing(it.uuid);
        status(sharePanel, `Se quitó el acceso de ${target.name}.`, 'ok');
    } catch (err) {
        btn.disabled = false;
        if (err.data?.conflict) await reloadSharing(it.uuid);
        status(sharePanel, err.message, 'error');
    }
});

async function reloadSharing(uuid) {
    await loadItems();
    state.sharing = findItem(uuid) || null;
    if (state.sharing) renderShares();
    else closePanels();
}

root.querySelectorAll('[data-action="close"]').forEach((b) => b.addEventListener('click', closePanels));
for (const overlay of [editorPanel, detailPanel, sharePanel]) {
    overlay.addEventListener('mousedown', (e) => {
        if (e.target === overlay && overlay !== editorPanel) closePanels(); // el editor no se cierra por accidente
    });
}
document.addEventListener('keydown', (e) => {
    if (e.key === 'Escape' && [editorPanel, detailPanel, sharePanel].some((p) => !p.hidden)) closePanels();
});

/* ───────── desbloqueo ───────── */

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
            Object.assign(state, unlocked);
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

applyFilterFromHash();

(async () => {
    const vaultKey = await loadVaultKey();
    if (!vaultKey) return showLocked();
    try {
        const keys = await fetchKeys();
        state.vaultKey = vaultKey;
        state.privateKey = await C.openPrivateKey(vaultKey, keys.protected_private_key, 'private-key');
        await showUnlocked();
    } catch {
        clearVaultKey();
        showLocked();
    }
})();
