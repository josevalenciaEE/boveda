/**
 * Cifrado de bases de datos internas. Misma jerarquía que los productos:
 *   llave de la lista (AES-256) ─ envuelta con la bóveda del dueño / sellada para quien la comparte
 *     ├─ cifra la ficha de la lista { nombre, descripción, origen, finalidad, base, conservación, campos }
 *     └─ cifra cada registro por separado, ligado a su lista y a su uuid (AAD)
 */
import * as C from './vault-crypto.js';

const metaAad = (listUuid) => `list:${listUuid}`;
const keyAad = (listUuid) => `list-key:${listUuid}`;
const recordAad = (listUuid, recordUuid) => `record:${listUuid}:${recordUuid}`;

export async function createList(vaultKey, listUuid, meta) {
    const listKey = await C.generateSymKey();
    return {
        listKey,
        payload: {
            uuid: listUuid,
            meta_ciphertext: await C.encryptJson(listKey, meta, metaAad(listUuid)),
            owner_key: await C.wrapSymKey(vaultKey, listKey, keyAad(listUuid)),
        },
    };
}

/** Abre la llave de una lista propia (envuelta) o recién transferida (sellada). */
export async function openOwnListKey(vaultKey, privateKey, listUuid, ownerKey) {
    return C.isWrappedOwnerKey(ownerKey) ? C.unwrapSymKey(vaultKey, ownerKey, keyAad(listUuid)) : C.openSealed(privateKey, ownerKey);
}

export async function wrapOwnListKey(vaultKey, listUuid, listKey) {
    return C.wrapSymKey(vaultKey, listKey, keyAad(listUuid));
}

export const openSharedListKey = (privateKey, sealed) => C.openSealed(privateKey, sealed);
export const sealListKey = (listKey, publicKey) => C.sealForPublicKey(publicKey, listKey);

export const encryptMeta = (listKey, listUuid, meta) => C.encryptJson(listKey, meta, metaAad(listUuid));
export const decryptMeta = (listKey, listUuid, ct) => C.decryptJson(listKey, ct, metaAad(listUuid));

export const encryptRecord = (listKey, listUuid, recordUuid, values) => C.encryptJson(listKey, values, recordAad(listUuid, recordUuid));
export const decryptRecord = (listKey, listUuid, recordUuid, ct) => C.decryptJson(listKey, ct, recordAad(listUuid, recordUuid));
