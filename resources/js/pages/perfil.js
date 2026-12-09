import * as C from '../crypto/vault-crypto.js';
import * as L from '../crypto/lists-crypto.js';
import { api } from '../lib/http.js';
import { clearVaultKey, storeVaultKey } from '../lib/session-keys.js';
import { busy, companyName, listProblems, readConfig, showStep, status, wireRecoveryKeyBlock } from '../lib/ui.js';

/*
 * Mi perfil. Cada acción sensible pide la contraseña maestra actual: con ella el navegador
 * abre la bóveda localmente (prueba de que es correcta) y envía solo el authKey derivado.
 */

const root = document.getElementById('perfil');
const cfg = readConfig(root);
const field = (form, name) => form.elements.namedItem(name);
let keysCache = null;

async function keys() {
    keysCache ??= await api(cfg.keys_url, { method: 'GET' });
    return keysCache;
}

/** Deriva desde la contraseña actual y abre la bóveda. Lanza un error legible si no corresponde. */
async function openWithCurrent(password) {
    if (!password) throw new Error('Ingresa tu contraseña maestra actual.');
    const k = await keys();
    const { authKey, wrapKey } = await C.deriveFromPassword(password, k.kdf_salt, k.kdf_iterations);
    try {
        const { vaultKey, privateKey } = await C.unlockVault(wrapKey, k);
        return { authKey, vaultKey, privateKey };
    } catch {
        throw new Error('La contraseña maestra actual no es correcta.');
    }
}

/* ───────── cambiar contraseña ───────── */

const pwSection = root.querySelector('[data-section="password"]');
const pwForm = pwSection.querySelector('[data-step="password"]');
const recoveryBlock = pwSection.querySelector('[data-step="recovery"]');
let pending = null; // { currentAuth, vaultKey, rewrap }

pwForm.addEventListener('submit', async (e) => {
    e.preventDefault();
    status(pwSection, '');
    const current = field(pwForm, 'current').value;
    const pw = field(pwForm, 'password').value;
    const problems = C.checkMasterPassword(pw).problems;
    if (pw !== field(pwForm, 'password_confirmation').value) problems.push('Las contraseñas nuevas no coinciden.');
    if (pw && pw === current) problems.push('La contraseña nueva debe ser distinta de la actual.');
    listProblems(pwSection, problems);
    if (problems.length) return;

    try {
        await busy(pwForm, 'Preparando llaves…', async () => {
            const { authKey, vaultKey } = await openWithCurrent(current);
            const rewrap = await C.rewrapForNewPassword(vaultKey, pw, C.newSaltB64(), cfg.kdf_iterations);
            pending = { currentAuth: authKey, vaultKey, rewrap };
        });
        pwForm.reset();
        wireRecoveryKeyBlock(recoveryBlock, pending.rewrap.recoveryKey, companyName(), confirmPassword);
        showStep(pwSection, 'recovery');
    } catch (err) {
        status(pwSection, err.message, 'error');
    }
});

async function confirmPassword() {
    try {
        await busy(recoveryBlock, 'Guardando…', () =>
            api('/perfil/contrasena', { body: { current_auth_key: pending.currentAuth, ...pending.rewrap.payload } }),
        );
        await storeVaultKey(pending.vaultKey); // la llave de bóveda no cambia; la pestaña sigue desbloqueada
        keysCache = null;
        pending = null;
        recoveryBlock.querySelector('[data-recovery-key]').textContent = '';
        showStep(pwSection, 'password');
        status(pwSection, 'Listo: tu contraseña maestra cambió y tus otras sesiones se cerraron. Te enviamos un correo de aviso.', 'ok');
    } catch (err) {
        status(pwSection, err.message, 'error');
    }
}

pwSection.querySelector('[data-action="cancel-password"]').addEventListener('click', () => {
    pending = null;
    recoveryBlock.querySelector('[data-recovery-key]').textContent = '';
    showStep(pwSection, 'password');
    status(pwSection, 'No se cambió la contraseña.');
});

/* ───────── huella de la llave pública ───────── */

root.querySelector('[data-fingerprint-card]')?.addEventListener('toggle', async (e) => {
    if (!e.currentTarget.open) return;
    const code = root.querySelector('[data-my-fingerprint]');
    try {
        code.textContent = await C.fingerprint((await keys()).public_key);
    } catch {
        code.textContent = 'No se pudo calcular';
    }
});

/* ───────── transferir bóveda ───────── */

const trSection = root.querySelector('[data-section="transfer"]');
const trForm = trSection.querySelector('[data-transfer-form]');
let recipients = [];

if (trForm) {
    const select = field(trForm, 'recipient_id');
    api(cfg.recipients_url, { method: 'GET' })
        .then((res) => {
            recipients = res.recipients;
            select.replaceChildren(
                new Option(recipients.length ? 'Elige una persona…' : 'No hay otras cuentas activas', ''),
                ...recipients.map((r) => new Option(`${r.name} (${r.email})`, String(r.user_id))),
            );
        })
        .catch((err) => status(trSection, err.message, 'error'));

    select.addEventListener('change', async () => {
        const r = recipients.find((x) => String(x.user_id) === select.value);
        trSection.querySelector('[data-recipient-fp]').textContent = r ? await C.fingerprint(r.public_key) : '—';
    });

    trForm.addEventListener('submit', async (e) => {
        e.preventDefault();
        status(trSection, '');
        const r = recipients.find((x) => String(x.user_id) === select.value);
        if (!r) return status(trSection, 'Elige a quién transferir tu bóveda.', 'error');
        if (!field(trForm, 'entiendo').checked) return status(trSection, 'Confirma que entiendes que la transferencia no se puede deshacer.', 'error');
        if (!window.confirm(`¿Transferir todos tus productos y bases de datos a ${r.name}? Dejarás de tener acceso a ellos.`)) return;

        try {
            const res = await busy(trForm, 'Transfiriendo…', async () => {
                const { authKey, vaultKey, privateKey } = await openWithCurrent(field(trForm, 'current').value);
                const { items } = await api(cfg.items_url, { method: 'GET' });
                const sealed = {};
                for (const it of items.filter((i) => i.permission === 'owner')) {
                    const itemKey = await C.openOwnerKey(vaultKey, privateKey, it.uuid, it.owner_key);
                    sealed[it.uuid] = await C.shareItemKey(itemKey, r.public_key);
                }
                const lists = {};
                if (cfg.lists_url) {
                    const res = await api(cfg.lists_url, { method: 'GET' });
                    for (const l of res.lists.filter((x) => x.permission === 'owner')) {
                        const listKey = await L.openOwnListKey(vaultKey, privateKey, l.uuid, l.owner_key);
                        lists[l.uuid] = await L.sealListKey(listKey, r.public_key);
                    }
                }
                if (!Object.keys(sealed).length && !Object.keys(lists).length) throw new Error('No tienes productos ni bases de datos propias para transferir.');
                return api('/perfil/transferir', { body: { current_auth_key: authKey, recipient_id: r.user_id, items: sealed, lists } });
            });
            trForm.replaceWith(Object.assign(document.createElement('p'), {
                className: 'note',
                textContent: `Se transfirieron ${res.count} producto(s) y ${res.lists ?? 0} base(s) de datos a ${res.recipient}. Les enviamos un correo a ambos.`,
            }));
            status(trSection, '');
        } catch (err) {
            status(trSection, err.message, 'error');
        }
    });
}

/* ───────── eliminar cuenta ───────── */

const delSection = root.querySelector('[data-section="delete"]');
const delForm = delSection.querySelector('[data-delete-form]');

if (delForm) {
    const destroyBtn = delForm.querySelector('.btn-destroy');
    const sync = () => {
        destroyBtn.disabled = !(field(delForm, 'current').value && field(delForm, 'confirmacion').value.trim() === 'ELIMINAR');
    };
    delForm.addEventListener('input', sync);
    delForm.addEventListener('reset', () => setTimeout(() => {
        sync();
        status(delSection, '');
    }));

    delForm.addEventListener('submit', async (e) => {
        e.preventDefault();
        if (field(delForm, 'confirmacion').value.trim() !== 'ELIMINAR') return status(delSection, 'Escribe ELIMINAR (en mayúsculas) para confirmar.', 'error');
        try {
            const res = await busy(delForm, 'Eliminando…', async () => {
                const { authKey } = await openWithCurrent(field(delForm, 'current').value);
                return api('/perfil', { method: 'DELETE', body: { current_auth_key: authKey, confirmacion: 'ELIMINAR' } });
            });
            clearVaultKey();
            window.location.assign(res.redirect);
        } catch (err) {
            sync();
            status(delSection, err.message, 'error');
        }
    });
}

/* ───────── confirmaciones (desvincular dispositivo) ───────── */
root.querySelectorAll('form[data-confirm]').forEach((form) => {
    form.addEventListener('submit', (e) => {
        if (!window.confirm(form.dataset.confirm)) e.preventDefault();
    });
});
