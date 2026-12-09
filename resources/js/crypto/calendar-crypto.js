/**
 * Cifrado del calendario:
 *   llave de la agenda (AES-256) ─ envuelta con la bóveda del dueño / sellada para quien la comparte
 *     ├─ cifra la ficha de la agenda { nombre, etiquetas }
 *     └─ envuelve la llave de cada tarea
 *   llave de la tarea (AES-256) ─ también sellada (RSA) para cada responsable
 *     ├─ cifra { titulo, notas, prioridad, etiqueta }
 *     └─ cifra cada adjunto (bytes) y su ficha { nombre, tipo }
 * Así un responsable sin acceso a la agenda puede abrir solo la tarea que le asignaron.
 */
import * as C from './vault-crypto.js';

const subtle = globalThis.crypto.subtle;
const metaAad = (cal) => `calendar:${cal}`;
const keyAad = (cal) => `calendar-key:${cal}`;
const taskKeyAad = (cal, task) => `task-key:${cal}:${task}`;
const taskAad = (task) => `task:${task}`;
const fileAad = (task, att) => `attachment:${task}:${att}`;
const fileMetaAad = (task, att) => `attachment-meta:${task}:${att}`;

/* ───────── agenda ───────── */

export async function createCalendar(vaultKey, uuid, meta) {
    const calKey = await C.generateSymKey();
    return {
        calKey,
        payload: {
            uuid,
            meta_ciphertext: await C.encryptJson(calKey, meta, metaAad(uuid)),
            owner_key: await C.wrapSymKey(vaultKey, calKey, keyAad(uuid)),
        },
    };
}

export const openOwnCalendarKey = (vaultKey, uuid, ownerKey) => C.unwrapSymKey(vaultKey, ownerKey, keyAad(uuid));
export const openSharedCalendarKey = (privateKey, sealed) => C.openSealed(privateKey, sealed);
export const sealKey = (key, publicKey) => C.sealForPublicKey(publicKey, key);
export const encryptCalendarMeta = (calKey, uuid, meta) => C.encryptJson(calKey, meta, metaAad(uuid));
export const decryptCalendarMeta = (calKey, uuid, ct) => C.decryptJson(calKey, ct, metaAad(uuid));

/* ───────── tareas ───────── */

/**
 * Cifra una tarea. Si no se entrega taskKey se crea una nueva.
 * assigneeKeys: { user_id: public_key } → devuelve { user_id: llave sellada }.
 */
export async function sealTask({ calKey, calUuid, taskUuid, data, taskKey = null, assigneeKeys = {} }) {
    const key = taskKey ?? (await C.generateSymKey());
    const assignees = {};
    for (const [id, pub] of Object.entries(assigneeKeys)) assignees[id] = await C.sealForPublicKey(pub, key);
    return {
        taskKey: key,
        ciphertext: await C.encryptJson(key, data, taskAad(taskUuid)),
        calendar_key: await C.wrapSymKey(calKey, key, taskKeyAad(calUuid, taskUuid)),
        assignees,
    };
}

/** Abre la llave de una tarea con la llave de la agenda, o con la llave sellada del responsable. */
export async function openTaskKey({ calKey, calUuid, taskUuid, calendarKey, sealedKey, privateKey }) {
    if (calKey && calendarKey) return C.unwrapSymKey(calKey, calendarKey, taskKeyAad(calUuid, taskUuid));
    if (sealedKey && privateKey) return C.openSealed(privateKey, sealedKey);
    throw new C.CryptoError('Sin llave para esta tarea');
}

export const decryptTask = (taskKey, taskUuid, ct) => C.decryptJson(taskKey, ct, taskAad(taskUuid));
export const encryptTask = (taskKey, taskUuid, data) => C.encryptJson(taskKey, data, taskAad(taskUuid));

/* ───────── adjuntos ───────── */

/** Cifra los bytes del archivo: salida = IV (12 bytes) ‖ texto cifrado + etiqueta GCM. */
export async function encryptFile(taskKey, taskUuid, attUuid, bytes, meta) {
    const iv = C.randomBytes(12);
    const ct = new Uint8Array(await subtle.encrypt({ name: 'AES-GCM', iv, additionalData: new TextEncoder().encode(fileAad(taskUuid, attUuid)) }, taskKey, bytes));
    const out = new Uint8Array(12 + ct.length);
    out.set(iv, 0);
    out.set(ct, 12);
    return { blob: out, meta_ciphertext: await C.encryptJson(taskKey, meta, fileMetaAad(taskUuid, attUuid)) };
}

export async function decryptFile(taskKey, taskUuid, attUuid, data) {
    const bytes = data instanceof Uint8Array ? data : new Uint8Array(data);
    try {
        return new Uint8Array(await subtle.decrypt(
            { name: 'AES-GCM', iv: bytes.slice(0, 12), additionalData: new TextEncoder().encode(fileAad(taskUuid, attUuid)) },
            taskKey,
            bytes.slice(12),
        ));
    } catch {
        throw new C.CryptoError('No se pudo descifrar el adjunto');
    }
}

export const decryptFileMeta = (taskKey, taskUuid, attUuid, ct) => C.decryptJson(taskKey, ct, fileMetaAad(taskUuid, attUuid));
