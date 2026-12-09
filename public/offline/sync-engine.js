/**
 * Motor de sincronización sin conexión (Calendario).
 * Lo usan la página del calendario y el service worker (sw.js). No descifra nada:
 * en el teléfono solo se guardan sobres cifrados, igual que en el servidor.
 *
 * Almacenes (IndexedDB "boveda-offline"):
 *   kv      → dispositivo (token), instantánea (llaves protegidas, agendas, personas), último resultado
 *   tasks   → tareas tal como las entrega el servidor (+ cambios locales aplicados)
 *   files   → adjuntos cifrados (descargados o creados sin conexión)
 *   outbox  → cambios pendientes de subir, en orden
 *
 * Pensado para crecer: el futuro módulo "Trabajos en terreno" puede usar la misma bandeja y API.
 */

export const DB_NAME = 'boveda-offline';
const VERSION = 1;
const API = '/api/sync';

let dbPromise = null;

function req(r) {
    return new Promise((resolve, reject) => {
        r.onsuccess = () => resolve(r.result);
        r.onerror = () => reject(r.error);
    });
}

export function openDb() {
    dbPromise ??= new Promise((resolve, reject) => {
        const r = indexedDB.open(DB_NAME, VERSION);
        r.onupgradeneeded = () => {
            const db = r.result;
            if (!db.objectStoreNames.contains('kv')) db.createObjectStore('kv');
            if (!db.objectStoreNames.contains('tasks')) db.createObjectStore('tasks', { keyPath: 'uuid' });
            if (!db.objectStoreNames.contains('files')) db.createObjectStore('files');
            if (!db.objectStoreNames.contains('outbox')) db.createObjectStore('outbox', { keyPath: 'seq', autoIncrement: true });
        };
        r.onsuccess = () => resolve(r.result);
        r.onerror = () => reject(r.error);
    });
    return dbPromise;
}

async function store(name, mode = 'readonly') {
    return (await openDb()).transaction(name, mode).objectStore(name);
}

export async function getKV(key) {
    return req((await store('kv')).get(key));
}
export async function setKV(key, value) {
    return req((await store('kv', 'readwrite')).put(value, key));
}
export async function delKV(key) {
    return req((await store('kv', 'readwrite')).delete(key));
}

export const device = () => getKV('device');
export const snapshot = () => getKV('snapshot');
export const lastResult = () => getKV('last_result');

export async function linkDevice(info) {
    await setKV('device', info);
}

/** Borra todo lo guardado en este dispositivo (desvincular, revocación o cambio de usuario). */
export async function wipe() {
    const db = await openDb();
    await Promise.all(['kv', 'tasks', 'files', 'outbox'].map((n) => req(db.transaction(n, 'readwrite').objectStore(n).clear())));
}

/* ───────── tareas y archivos locales ───────── */

export async function localTasks() {
    return req((await store('tasks')).getAll());
}
export async function getTask(uuid) {
    return req((await store('tasks')).get(uuid));
}
export async function putTask(raw) {
    return req((await store('tasks', 'readwrite')).put(raw));
}
export async function removeTask(uuid) {
    return req((await store('tasks', 'readwrite')).delete(uuid));
}
export async function putFile(uuid, bytes) {
    return req((await store('files', 'readwrite')).put(bytes, uuid));
}
export async function getFile(uuid) {
    return req((await store('files')).get(uuid));
}
async function fileKeys() {
    return req((await store('files')).getAllKeys());
}
export async function removeFile(uuid) {
    return deleteFile(uuid);
}
async function deleteFile(uuid) {
    return req((await store('files', 'readwrite')).delete(uuid));
}

/* ───────── bandeja de salida ───────── */

const newId = () => (globalThis.crypto?.randomUUID ? crypto.randomUUID() : `${Date.now()}-${Math.random().toString(16).slice(2)}`);

/** op: { type, uuid, data?, task? }  → se guarda con op_id, hora real y estado "pending". */
export async function queue(op) {
    const entry = { op_id: newId(), at: new Date().toISOString(), status: 'pending', ...op };
    entry.seq = await req((await store('outbox', 'readwrite')).add(entry));
    return entry;
}
export async function outbox() {
    return req((await store('outbox')).getAll());
}
export async function pendingCount() {
    return (await outbox()).length;
}
async function putOp(op) {
    return req((await store('outbox', 'readwrite')).put(op));
}
export async function removeOp(seq) {
    return req((await store('outbox', 'readwrite')).delete(seq));
}
/** Reemplaza una operación (fusionada, editada o para reintentar) o la descarta si op = null. */
export async function resolveOp(seq, op) {
    if (!op) return removeOp(seq);
    // nuevo op_id: el servidor guarda el resultado de cada op_id, y esto es un intento distinto
    return putOp({ ...op, seq, op_id: newId(), status: 'pending', error: null, server: null });
}

/* ───────── red ───────── */

class SyncHttpError extends Error {
    constructor(status, message) {
        super(message);
        this.status = status;
    }
}

async function call(path, { method = 'GET', body, form, token, fetchImpl, raw = false } = {}) {
    const headers = { Accept: 'application/json', Authorization: `Bearer ${token}` };
    if (body !== undefined) headers['Content-Type'] = 'application/json';
    const res = await fetchImpl(`${API}${path}`, { method, headers, body: form ?? (body === undefined ? undefined : JSON.stringify(body)), credentials: 'omit' });
    if (res.status === 401) throw new SyncHttpError(401, 'El dispositivo fue desvinculado o su vinculación venció.');
    if (!res.ok) {
        let msg = `Error del servidor (${res.status}).`;
        try {
            msg = (await res.json()).message || msg;
        } catch {
            /* sin JSON */
        }
        throw new SyncHttpError(res.status, msg);
    }
    return raw ? res : res.json();
}

const hasLocks = () => typeof navigator !== 'undefined' && navigator.locks?.request;

/**
 * Sube los cambios pendientes y descarga la instantánea de los próximos días.
 * @returns {Promise<{status:'ok'|'error'|'offline'|'revoked'|'unlinked', pushed:number, conflicts:number, errors:number, messages:string[], at:string}>}
 */
export async function sync({ fetchImpl = globalThis.fetch.bind(globalThis) } = {}) {
    const run = () => syncNow(fetchImpl);
    return hasLocks() ? navigator.locks.request('boveda-cal-sync', run) : run();
}

async function syncNow(fetchImpl) {
    const dev = await device();
    const result = { status: 'ok', pushed: 0, conflicts: 0, errors: 0, messages: [], at: new Date().toISOString() };
    if (!dev?.token) return { ...result, status: 'unlinked' };
    if (typeof navigator !== 'undefined' && navigator.onLine === false) return { ...result, status: 'offline' };
    try {
        await push(dev.token, fetchImpl, result);
        await pull(dev.token, fetchImpl);
    } catch (err) {
        if (err.status === 401) {
            await wipe();
            return { ...result, status: 'revoked', messages: [err.message] };
        }
        const offline = !err.status; // error de red: sin conexión
        result.status = offline ? 'offline' : 'error';
        result.messages.push(offline ? 'Sin conexión con el servidor.' : err.message);
    }
    const remaining = await outbox();
    result.conflicts = remaining.filter((o) => o.status === 'conflict').length;
    result.errors = remaining.filter((o) => o.status === 'error').length;
    if (result.status === 'ok' && (result.conflicts || result.errors)) result.status = 'error';
    await setKV('last_result', result);
    return result;
}

async function push(token, fetchImpl, result) {
    const ops = (await outbox()).sort((a, b) => a.seq - b.seq);
    const plain = ops.filter((o) => o.status === 'pending' && o.type !== 'attachment.add');
    if (plain.length) {
        const res = await call('/calendario', {
            method: 'POST', token, fetchImpl,
            body: { ops: plain.map(({ op_id, type, uuid, at, data }) => ({ op_id, type, uuid, at, data: data ?? {} })) },
        });
        const byId = new Map(res.results.map((r) => [r.op_id, r]));
        for (const op of plain) {
            const r = byId.get(op.op_id);
            if (!r) continue;
            if (r.status === 'ok') {
                await removeOp(op.seq);
                result.pushed++;
            } else if (r.status === 'conflict') {
                await putOp({ ...op, status: 'conflict', server: r.task ?? null, error: r.message ?? null });
            } else {
                await putOp({ ...op, status: 'error', error: r.message ?? 'No se pudo aplicar el cambio.' });
                result.messages.push(r.message ?? 'No se pudo aplicar un cambio.');
            }
        }
    }

    // adjuntos: después de crear sus tareas
    const blocked = new Set((await outbox()).filter((o) => o.type === 'task.create').map((o) => o.uuid));
    for (const op of (await outbox()).filter((o) => o.type === 'attachment.add' && o.status === 'pending')) {
        if (blocked.has(op.task)) continue;
        const bytes = await getFile(op.uuid);
        if (!bytes) {
            await putOp({ ...op, status: 'error', error: 'El archivo ya no está en este dispositivo.' });
            continue;
        }
        const form = new FormData();
        form.append('op_id', op.op_id);
        form.append('uuid', op.uuid);
        form.append('meta_ciphertext', op.data.meta_ciphertext);
        form.append('archivo', new Blob([bytes], { type: 'application/octet-stream' }), 'adjunto.bin');
        try {
            await call(`/adjuntos/${op.task}`, { method: 'POST', form, token, fetchImpl });
            await removeOp(op.seq);
            result.pushed++;
        } catch (err) {
            if (!err.status || err.status === 401) throw err;
            await putOp({ ...op, status: 'error', error: err.message });
            result.messages.push(err.message);
        }
    }
}

async function pull(token, fetchImpl) {
    const snap = await call('/calendario', { token, fetchImpl });
    const pending = await outbox();
    const touched = new Set(pending.flatMap((o) => [o.uuid, o.task].filter(Boolean)));
    const local = await localTasks();

    // tareas: la versión del servidor, salvo las que tienen cambios locales sin subir
    const incoming = new Map(snap.tasks.map((t) => [t.uuid, t]));
    for (const t of local) if (!incoming.has(t.uuid) && !touched.has(t.uuid)) await removeTask(t.uuid);
    for (const t of snap.tasks) if (!touched.has(t.uuid)) await putTask(t);

    // adjuntos: se descargan todos los de la ventana; se quitan los que ya no corresponden
    const wanted = new Set();
    for (const t of [...snap.tasks, ...local.filter((x) => touched.has(x.uuid))]) for (const a of t.attachments ?? []) wanted.add(a.uuid);
    for (const op of pending) if (op.type === 'attachment.add') wanted.add(op.uuid);
    const have = new Set(await fileKeys());
    for (const uuid of have) if (!wanted.has(uuid)) await deleteFile(uuid);
    for (const t of snap.tasks) {
        for (const a of t.attachments ?? []) {
            if (have.has(a.uuid)) continue;
            try {
                const res = await call(`/adjuntos/${a.uuid}`, { token, fetchImpl, raw: true });
                await putFile(a.uuid, new Uint8Array(await res.arrayBuffer()));
            } catch (err) {
                if (!err.status || err.status === 401) throw err; // sin red o revocado: se corta
                /* adjunto vencido o borrado: se omite */
            }
        }
    }

    const { tasks, ...rest } = snap;
    await setKV('snapshot', { ...rest, pulled_at: new Date().toISOString() });
    const dev = await device();
    if (dev && snap.device) await setKV('device', { ...dev, ...snap.device, token: dev.token });
}

/** Desvincula este dispositivo en el servidor (si hay red) y borra los datos locales. */
export async function unlink({ fetchImpl = globalThis.fetch.bind(globalThis) } = {}) {
    const dev = await device();
    if (dev?.token) {
        try {
            await call('/dispositivo', { method: 'DELETE', token: dev.token, fetchImpl });
        } catch {
            /* sin red: el token igual se puede revocar desde Mi perfil */
        }
    }
    await wipe();
}

/** Texto del aviso que pidió la empresa. */
export function resultMessage(r) {
    if (r.status === 'revoked') return { title: 'Sincronizar calendario y tareas: Dispositivo desvinculado', body: 'Vuelve a vincularlo desde el calendario para trabajar sin conexión.' };
    if (r.status === 'offline') return { title: 'Sincronizar calendario y tareas: Pendiente', body: 'Sin conexión. Se subirá automáticamente al volver la señal.' };
    if (r.status === 'ok') return { title: 'Sincronizar calendario y tareas: Realizado', body: r.pushed ? `${r.pushed} cambio(s) subidos.` : 'Todo al día.' };
    const parts = [];
    if (r.errors) parts.push(`${r.errors} cambio(s) no se pudieron subir`);
    if (r.conflicts) parts.push(`${r.conflicts} para revisar`);
    return { title: 'Sincronizar calendario y tareas: Con errores', body: `${parts.join(' · ') || r.messages[0] || 'Error al sincronizar.'} Abre el calendario para ver el detalle.` };
}
