import { exportSymKey, importSymKey, toB64, fromB64 } from '../crypto/vault-crypto.js';

/*
 * La llave de bóveda descifrada vive en sessionStorage: solo esta pestaña, se borra al cerrarla.
 * El riesgo residual es XSS; por eso la CSP en producción solo permite scripts propios.
 */
const KEY = 'bv.vault';

export async function storeVaultKey(vaultKey) {
    sessionStorage.setItem(KEY, toB64(await exportSymKey(vaultKey)));
}

export async function loadVaultKey() {
    const raw = sessionStorage.getItem(KEY);
    if (!raw) return null;
    try {
        return await importSymKey(fromB64(raw));
    } catch {
        sessionStorage.removeItem(KEY);
        return null;
    }
}

export function clearVaultKey() {
    sessionStorage.removeItem(KEY);
}

/** Bloquea por inactividad (mouse, teclado, toque o scroll reinician el contador). */
export function startAutoLock(minutes, onLock) {
    let timer;
    const reset = () => {
        clearTimeout(timer);
        timer = setTimeout(() => {
            clearVaultKey();
            onLock();
        }, minutes * 60_000);
    };
    ['mousemove', 'keydown', 'pointerdown', 'scroll', 'touchstart'].forEach((ev) => window.addEventListener(ev, reset, { passive: true }));
    reset();
    return () => clearTimeout(timer);
}
