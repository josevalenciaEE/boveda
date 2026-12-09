import { deriveFromPassword, unlockVault } from '../crypto/vault-crypto.js';
import { api } from '../lib/http.js';
import { storeVaultKey, clearVaultKey } from '../lib/session-keys.js';
import { busy, showStep, status } from '../lib/ui.js';

const root = document.getElementById('login');
const pwForm = root.querySelector('[data-step="password"]');
const codeForm = root.querySelector('[data-step="two_factor"]');
let wrapKey = null; // vive solo en memoria de esta página

clearVaultKey();

pwForm.addEventListener('submit', async (e) => {
    e.preventDefault();
    const email = pwForm.elements.namedItem('email').value.trim();
    const password = pwForm.elements.namedItem('password').value;
    if (!email || !password) return status(root, 'Completa correo y contraseña.', 'error');

    try {
        await busy(pwForm, 'Derivando llaves…', async () => {
            status(root, '');
            const params = await api('/login/parametros', { body: { email } });
            const derived = await deriveFromPassword(password, params.kdf_salt, params.kdf_iterations);
            await api('/login', { body: { email, auth_key: derived.authKey } });
            wrapKey = derived.wrapKey;
        });
        pwForm.elements.namedItem('password').value = '';
        showStep(root, 'two_factor');
    } catch (err) {
        status(root, err.message, 'error');
    }
});

codeForm.addEventListener('submit', async (e) => {
    e.preventDefault();
    try {
        await busy(codeForm, 'Verificando…', async () => {
            const res = await api('/login/2fa', { body: { code: codeForm.elements.namedItem('code').value } });
            const { vaultKey } = await unlockVault(wrapKey, res.keys);
            await storeVaultKey(vaultKey);
            wrapKey = null;
            window.location.assign(res.redirect);
        });
    } catch (err) {
        codeForm.elements.namedItem('code').value = '';
        if (err.data?.restart) {
            wrapKey = null;
            showStep(root, 'password');
        }
        status(root, err.message, 'error');
    }
});
