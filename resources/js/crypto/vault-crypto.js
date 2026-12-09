/**
 * Bóveda — núcleo criptográfico de conocimiento cero.
 *
 * Todo el cifrado ocurre en el navegador con la Web Crypto API.
 * El servidor solo recibe y guarda:
 *   - authKey: prueba de conocimiento de la contraseña maestra (el servidor la vuelve a hashear)
 *   - sobres cifrados ("v1.<iv>.<ciphertext>") y llaves envueltas con RSA-OAEP
 * Nunca recibe la contraseña maestra, la llave de bóveda ni datos en claro.
 *
 * Jerarquía de llaves:
 *   contraseña maestra ──PBKDF2──▶ llave raíz ──HKDF──┬─▶ authKey (se envía, el servidor la hashea)
 *                                                     └─▶ wrapKey (envuelve la llave de bóveda)
 *   llave de bóveda (AES-256, aleatoria por usuario)
 *     ├─ cifra la llave privada RSA del usuario
 *     └─ envuelve las llaves de los registros propios
 *   llave de registro (AES-256, aleatoria por registro)
 *     └─ cifra { producto, usuario, contraseña, url, comentario }
 *   par RSA-OAEP del usuario → recibe llaves de registros compartidos
 *   par RSA-OAEP de la organización → custodia (escrow) de las llaves de bóveda (recuperación opción B)
 *   clave de recuperación personal → segunda envoltura de la llave de bóveda
 */

const subtle = globalThis.crypto.subtle;
const te = new TextEncoder();
const td = new TextDecoder();

export const KDF_DEFAULT_ITERATIONS = 600_000;
export const ENVELOPE_VERSION = 'v1';
const RSA_PARAMS = { name: 'RSA-OAEP', modulusLength: 3072, publicExponent: new Uint8Array([1, 0, 1]), hash: 'SHA-256' };
const RSA_IMPORT = { name: 'RSA-OAEP', hash: 'SHA-256' };

/* ───────────── utilidades ───────────── */

export function randomBytes(n) {
    const out = new Uint8Array(n);
    globalThis.crypto.getRandomValues(out);
    return out;
}

export function toB64(bytes) {
    const u8 = bytes instanceof Uint8Array ? bytes : new Uint8Array(bytes);
    let s = '';
    for (let i = 0; i < u8.length; i += 0x8000) s += String.fromCharCode(...u8.subarray(i, i + 0x8000));
    return btoa(s);
}

export function fromB64(b64) {
    if (typeof b64 !== 'string' || b64.length === 0) throw new CryptoError('Dato base64 vacío o inválido');
    const s = atob(b64);
    const out = new Uint8Array(s.length);
    for (let i = 0; i < s.length; i++) out[i] = s.charCodeAt(i);
    return out;
}

export class CryptoError extends Error {
    constructor(message) {
        super(message);
        this.name = 'CryptoError';
    }
}

function aadBytes(aad) {
    return aad === undefined || aad === null ? undefined : te.encode(String(aad));
}

/* ───────────── sobres AES-256-GCM ───────────── */

export async function aesEncrypt(key, plaintextBytes, aad) {
    const iv = randomBytes(12);
    const params = { name: 'AES-GCM', iv };
    const a = aadBytes(aad);
    if (a) params.additionalData = a;
    const ct = await subtle.encrypt(params, key, plaintextBytes);
    return `${ENVELOPE_VERSION}.${toB64(iv)}.${toB64(ct)}`;
}

export async function aesDecrypt(key, envelope, aad) {
    const parts = typeof envelope === 'string' ? envelope.split('.') : [];
    if (parts.length !== 3 || parts[0] !== ENVELOPE_VERSION) throw new CryptoError('Formato de sobre cifrado no reconocido');
    const params = { name: 'AES-GCM', iv: fromB64(parts[1]) };
    const a = aadBytes(aad);
    if (a) params.additionalData = a;
    try {
        return new Uint8Array(await subtle.decrypt(params, key, fromB64(parts[2])));
    } catch {
        throw new CryptoError('No se pudo descifrar: llave incorrecta o datos alterados');
    }
}

export async function encryptJson(key, obj, aad) {
    return aesEncrypt(key, te.encode(JSON.stringify(obj)), aad);
}

export async function decryptJson(key, envelope, aad) {
    return JSON.parse(td.decode(await aesDecrypt(key, envelope, aad)));
}

/* ───────────── llaves simétricas ───────────── */

export async function generateSymKey() {
    return subtle.generateKey({ name: 'AES-GCM', length: 256 }, true, ['encrypt', 'decrypt']);
}

export async function importSymKey(rawBytes, extractable = true) {
    if (rawBytes.length !== 32) throw new CryptoError('La llave simétrica debe tener 32 bytes');
    return subtle.importKey('raw', rawBytes, { name: 'AES-GCM' }, extractable, ['encrypt', 'decrypt']);
}

export async function exportSymKey(key) {
    return new Uint8Array(await subtle.exportKey('raw', key));
}

/** Envuelve una llave simétrica con otra (AES-GCM). */
export async function wrapSymKey(wrappingKey, key, aad) {
    return aesEncrypt(wrappingKey, await exportSymKey(key), aad);
}

export async function unwrapSymKey(wrappingKey, envelope, aad) {
    return importSymKey(await aesDecrypt(wrappingKey, envelope, aad));
}

/* ───────────── contraseña maestra ───────────── */

/**
 * Deriva desde la contraseña maestra:
 *  - authKey (base64): se envía al servidor en lugar de la contraseña
 *  - wrapKey (CryptoKey, no exportable): envuelve la llave de bóveda; nunca sale del navegador
 */
export async function deriveFromPassword(password, saltB64, iterations = KDF_DEFAULT_ITERATIONS) {
    if (typeof password !== 'string' || password.length === 0) throw new CryptoError('Contraseña vacía');
    if (!Number.isInteger(iterations) || iterations < 100_000) throw new CryptoError('Parámetros de derivación inseguros');
    const base = await subtle.importKey('raw', te.encode(password.normalize('NFKC')), 'PBKDF2', false, ['deriveBits']);
    const rootBits = await subtle.deriveBits({ name: 'PBKDF2', hash: 'SHA-256', salt: fromB64(saltB64), iterations }, base, 256);
    return deriveFromRoot(new Uint8Array(rootBits));
}

async function deriveFromRoot(rootBytes, labelPrefix = 'boveda') {
    const root = await subtle.importKey('raw', rootBytes, 'HKDF', false, ['deriveBits', 'deriveKey']);
    const hk = (info) => ({ name: 'HKDF', hash: 'SHA-256', salt: new Uint8Array(32), info: te.encode(`${labelPrefix}:${info}`) });
    const authBits = await subtle.deriveBits(hk('auth'), root, 256);
    const wrapKey = await subtle.deriveKey(hk('wrap'), root, { name: 'AES-GCM', length: 256 }, false, ['encrypt', 'decrypt']);
    return { authKey: toB64(authBits), wrapKey };
}

export function newSaltB64() {
    return toB64(randomBytes(16));
}

/** Política mínima de contraseña maestra (el servidor nunca la ve, así que se valida aquí). */
export function checkMasterPassword(pw) {
    const problems = [];
    if (typeof pw !== 'string' || pw.length < 12) problems.push('Debe tener al menos 12 caracteres.');
    const classes = [/[a-z]/, /[A-Z]/, /[0-9]/, /[^A-Za-z0-9]/].filter((r) => r.test(pw || '')).length;
    if ((pw || '').length < 16 && classes < 3) problems.push('Usa al menos 3 tipos de caracteres (minúsculas, mayúsculas, números, símbolos) o una frase de 16+ caracteres.');
    if (/^(.)\1+$/.test(pw || '')) problems.push('No puede ser un solo carácter repetido.');
    return { ok: problems.length === 0, problems };
}

/* ───────────── clave de recuperación personal ───────────── */

const CROCKFORD = '0123456789ABCDEFGHJKMNPQRSTVWXYZ';

function base32Encode(bytes) {
    let bits = 0, value = 0, out = '';
    for (const b of bytes) {
        value = (value << 8) | b;
        bits += 8;
        while (bits >= 5) {
            out += CROCKFORD[(value >>> (bits - 5)) & 31];
            bits -= 5;
        }
    }
    if (bits > 0) out += CROCKFORD[(value << (5 - bits)) & 31];
    return out;
}

function base32Decode(str) {
    let bits = 0, value = 0;
    const out = [];
    for (const ch of str) {
        const idx = CROCKFORD.indexOf(ch);
        if (idx < 0) throw new CryptoError('La clave de recuperación tiene caracteres inválidos');
        value = (value << 5) | idx;
        bits += 5;
        if (bits >= 8) {
            out.push((value >>> (bits - 8)) & 255);
            bits -= 8;
        }
    }
    return new Uint8Array(out);
}

/** Normaliza lo que el usuario escribe: mayúsculas, sin guiones/espacios, O→0, I/L→1. */
export function normalizeRecoveryKey(input) {
    return String(input || '').toUpperCase().replace(/[\s-]/g, '').replace(/O/g, '0').replace(/[IL]/g, '1');
}

/** 20 bytes aleatorios (160 bits) → 32 caracteres en 8 grupos de 4. */
export function generateRecoveryKey() {
    const raw = randomBytes(20);
    const code = base32Encode(raw);
    return code.match(/.{4}/g).join('-');
}

async function recoveryWrapKey(recoveryKey) {
    const normalized = normalizeRecoveryKey(recoveryKey);
    if (normalized.length !== 32) throw new CryptoError('La clave de recuperación debe tener 32 caracteres');
    const raw = base32Decode(normalized);
    const { wrapKey } = await deriveFromRoot(raw, 'boveda-recovery');
    return wrapKey;
}

/* ───────────── RSA-OAEP (compartir y custodia) ───────────── */

export async function generateKeyPair() {
    const pair = await subtle.generateKey(RSA_PARAMS, true, ['encrypt', 'decrypt']);
    const spki = await subtle.exportKey('spki', pair.publicKey);
    return { publicKey: toB64(spki), privateKey: pair.privateKey };
}

export async function importPublicKey(spkiB64) {
    return subtle.importKey('spki', fromB64(spkiB64), RSA_IMPORT, false, ['encrypt']);
}

export async function protectPrivateKey(vaultKey, privateKey, aad) {
    const pkcs8 = await subtle.exportKey('pkcs8', privateKey);
    return aesEncrypt(vaultKey, new Uint8Array(pkcs8), aad);
}

export async function openPrivateKey(vaultKey, envelope, aad) {
    const pkcs8 = await aesDecrypt(vaultKey, envelope, aad);
    return subtle.importKey('pkcs8', pkcs8, RSA_IMPORT, false, ['decrypt']);
}

/** Envuelve una llave simétrica para el dueño de una llave pública. */
export async function sealForPublicKey(publicKeyB64, symKey) {
    const pub = await importPublicKey(publicKeyB64);
    return toB64(await subtle.encrypt({ name: 'RSA-OAEP' }, pub, await exportSymKey(symKey)));
}

export async function openSealed(privateKey, sealedB64) {
    try {
        const raw = new Uint8Array(await subtle.decrypt({ name: 'RSA-OAEP' }, privateKey, fromB64(sealedB64)));
        return importSymKey(raw);
    } catch (e) {
        if (e instanceof CryptoError) throw e;
        throw new CryptoError('No se pudo abrir la llave compartida');
    }
}

/** Huella legible de una llave pública, para verificar entre personas que nadie la sustituyó. */
export async function fingerprint(publicKeyB64) {
    const hash = new Uint8Array(await subtle.digest('SHA-256', fromB64(publicKeyB64)));
    return base32Encode(hash.subarray(0, 15)).match(/.{4}/g).join(' ');
}

/* ───────────── flujos de cuenta ───────────── */

/**
 * Crea todo el material criptográfico de una cuenta nueva (activación por invitación).
 * Si createOrganizationKey = true (primer administrador), además crea el par de la organización.
 * Devuelve lo que se envía al servidor (payload) y lo que solo ve el usuario (recoveryKey, vaultKey).
 */
export async function createAccount({ password, salt, iterations = KDF_DEFAULT_ITERATIONS, orgPublicKey = null, createOrganizationKey = false }) {
    const check = checkMasterPassword(password);
    if (!check.ok) throw new CryptoError(check.problems.join(' '));
    if (!orgPublicKey && !createOrganizationKey) throw new CryptoError('Falta la llave pública de la organización');

    const { authKey, wrapKey } = await deriveFromPassword(password, salt, iterations);
    const vaultKey = await generateSymKey();
    const userPair = await generateKeyPair();
    const recoveryKey = generateRecoveryKey();

    const payload = {
        auth_key: authKey,
        kdf_salt: salt,
        kdf_iterations: iterations,
        protected_vault_key: await wrapSymKey(wrapKey, vaultKey, 'vault-key'),
        public_key: userPair.publicKey,
        protected_private_key: await protectPrivateKey(vaultKey, userPair.privateKey, 'private-key'),
        recovery_vault_key: await wrapSymKey(await recoveryWrapKey(recoveryKey), vaultKey, 'recovery'),
    };

    let orgPub = orgPublicKey;
    if (createOrganizationKey) {
        const orgPair = await generateKeyPair();
        orgPub = orgPair.publicKey;
        payload.organization = {
            public_key: orgPair.publicKey,
            // la llave privada de la organización queda cifrada con la bóveda del administrador
            protected_private_key: await protectPrivateKey(vaultKey, orgPair.privateKey, 'org-private-key'),
        };
    }
    payload.escrow_vault_key = await sealForPublicKey(orgPub, vaultKey);

    return { payload, recoveryKey, vaultKey };
}

/** Desbloquea la bóveda tras un inicio de sesión exitoso. */
export async function unlockVault(wrapKey, keys) {
    const vaultKey = await unwrapSymKey(wrapKey, keys.protected_vault_key, 'vault-key');
    const privateKey = await openPrivateKey(vaultKey, keys.protected_private_key, 'private-key');
    return { vaultKey, privateKey };
}

/** Recuperación con la clave personal: devuelve la llave de bóveda o lanza CryptoError. */
export async function recoverWithRecoveryKey(recoveryKey, recoveryVaultKeyEnvelope) {
    return unwrapSymKey(await recoveryWrapKey(recoveryKey), recoveryVaultKeyEnvelope, 'recovery');
}

/** Recuperación organizacional (opción B): el administrador abre la custodia con la llave de la organización. */
export async function recoverWithOrganization(adminVaultKey, orgProtectedPrivateKey, escrowVaultKey) {
    const orgPrivate = await openPrivateKey(adminVaultKey, orgProtectedPrivateKey, 'org-private-key');
    return openSealed(orgPrivate, escrowVaultKey);
}

/**
 * Vuelve a envolver una llave de bóveda existente con una contraseña nueva
 * (cambio de contraseña o recuperación). Genera también una clave de recuperación nueva.
 */
export async function rewrapForNewPassword(vaultKey, newPassword, newSalt, iterations = KDF_DEFAULT_ITERATIONS) {
    const check = checkMasterPassword(newPassword);
    if (!check.ok) throw new CryptoError(check.problems.join(' '));
    const { authKey, wrapKey } = await deriveFromPassword(newPassword, newSalt, iterations);
    const recoveryKey = generateRecoveryKey();
    return {
        recoveryKey,
        payload: {
            auth_key: authKey,
            kdf_salt: newSalt,
            kdf_iterations: iterations,
            protected_vault_key: await wrapSymKey(wrapKey, vaultKey, 'vault-key'),
            recovery_vault_key: await wrapSymKey(await recoveryWrapKey(recoveryKey), vaultKey, 'recovery'),
        },
    };
}

/* ───────────── registros de la bóveda ───────────── */

/** Campos permitidos de un registro; todo va dentro del sobre cifrado, incluido el nombre del producto. */
export const ITEM_FIELDS = ['producto', 'usuario', 'contrasena', 'url', 'comentario'];

function cleanItem(data) {
    const out = {};
    for (const f of ITEM_FIELDS) out[f] = typeof data?.[f] === 'string' ? data[f] : '';
    if (!out.producto.trim()) throw new CryptoError('El producto es obligatorio');
    return out;
}

/** Crea un registro nuevo: llave propia + datos cifrados + llave envuelta para el dueño. */
export async function createItem(vaultKey, itemUuid, data) {
    const itemKey = await generateSymKey();
    return {
        itemKey,
        payload: {
            uuid: itemUuid,
            ciphertext: await encryptJson(itemKey, cleanItem(data), `item:${itemUuid}`),
            owner_key: await wrapSymKey(vaultKey, itemKey, `item-key:${itemUuid}`),
        },
    };
}

export async function openOwnItemKey(vaultKey, itemUuid, ownerKeyEnvelope) {
    return unwrapSymKey(vaultKey, ownerKeyEnvelope, `item-key:${itemUuid}`);
}

/** ¿La llave del dueño está envuelta con su bóveda (sobre "v1.") o sellada con RSA (recién transferida)? */
export function isWrappedOwnerKey(ownerKey) {
    return typeof ownerKey === 'string' && ownerKey.startsWith(`${ENVELOPE_VERSION}.`);
}

/**
 * Abre la llave de un registro propio. Tras una transferencia de bóveda la llave llega
 * sellada con la llave pública del nuevo dueño; en ese caso se abre con su llave privada.
 */
export async function openOwnerKey(vaultKey, privateKey, itemUuid, ownerKey) {
    return isWrappedOwnerKey(ownerKey)
        ? openOwnItemKey(vaultKey, itemUuid, ownerKey)
        : openSealed(privateKey, ownerKey);
}

/** Envuelve la llave de un registro con la bóveda del dueño (normaliza una llave transferida). */
export async function wrapOwnItemKey(vaultKey, itemUuid, itemKey) {
    return wrapSymKey(vaultKey, itemKey, `item-key:${itemUuid}`);
}

export async function openSharedItemKey(privateKey, sealedKey) {
    return openSealed(privateKey, sealedKey);
}

export async function readItem(itemKey, itemUuid, ciphertext) {
    return decryptJson(itemKey, ciphertext, `item:${itemUuid}`);
}

export async function updateItem(itemKey, itemUuid, data) {
    return encryptJson(itemKey, cleanItem(data), `item:${itemUuid}`);
}

/** Comparte la llave del registro con otro usuario (cifrada con su llave pública). */
export async function shareItemKey(itemKey, recipientPublicKey) {
    return sealForPublicKey(recipientPublicKey, itemKey);
}

/**
 * Revoca un acceso: rota la llave del registro, lo vuelve a cifrar y
 * entrega la llave nueva solo al dueño y a quienes mantienen acceso.
 */
export async function rotateItem(vaultKey, itemUuid, data, remainingRecipientPublicKeys = {}) {
    const { itemKey, payload } = await createItem(vaultKey, itemUuid, data);
    const shares = {};
    for (const [userId, pub] of Object.entries(remainingRecipientPublicKeys)) shares[userId] = await shareItemKey(itemKey, pub);
    return { itemKey, payload: { ...payload, shares } };
}

/* ───────────── generador de contraseñas ───────────── */

export function generatePassword(length = 20, { symbols = true } = {}) {
    const sets = ['abcdefghijkmnopqrstuvwxyz', 'ABCDEFGHJKLMNPQRSTUVWXYZ', '23456789'];
    if (symbols) sets.push('!@#$%^&*()-_=+[]{};:,.?');
    const all = sets.join('');
    // entero uniforme en [0, n) con muestreo por rechazo (sin sesgo de módulo)
    const randInt = (n) => {
        const limit = 256 - (256 % n);
        for (;;) {
            const b = randomBytes(1)[0];
            if (b < limit) return b % n;
        }
    };
    const pick = (alphabet) => alphabet[randInt(alphabet.length)];
    const chars = sets.map(pick);
    while (chars.length < length) chars.push(pick(all));
    for (let i = chars.length - 1; i > 0; i--) {
        const j = randInt(i + 1);
        [chars[i], chars[j]] = [chars[j], chars[i]];
    }
    return chars.join('');
}
