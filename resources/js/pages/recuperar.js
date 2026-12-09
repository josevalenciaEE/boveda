import { checkMasterPassword, newSaltB64, recoverWithRecoveryKey, rewrapForNewPassword } from '../crypto/vault-crypto.js';
import { api } from '../lib/http.js';
import { clearVaultKey } from '../lib/session-keys.js';
import { busy, companyName, listProblems, readConfig, showStep, status, wireRecoveryKeyBlock } from '../lib/ui.js';

const root = document.getElementById('recuperar');
const cfg = readConfig(root);
const base = `/recuperar/${encodeURIComponent(cfg.token)}`;
const verifyForm = root.querySelector('[data-step="verify"]');
const resetForm = root.querySelector('[data-step="reset"]');
const newRecovery = root.querySelector('[data-step="new_recovery"]');
const helpLink = root.querySelector('[data-help-link]');

let recoveryVaultKey = null;
let pending = null;

clearVaultKey();
helpLink.hidden = false;

verifyForm.addEventListener('submit', async (e) => {
    e.preventDefault();
    try {
        const res = await busy(verifyForm, 'Verificando…', () => api(`${base}/verificar`, { body: { code: verifyForm.elements.namedItem('code').value } }));
        recoveryVaultKey = res.recovery_vault_key;
        status(root, '');
        showStep(root, 'reset');
    } catch (err) {
        verifyForm.elements.namedItem('code').value = '';
        status(root, err.message, 'error');
    }
});

resetForm.addEventListener('submit', async (e) => {
    e.preventDefault();
    status(root, '');
    const pw = resetForm.elements.namedItem('password').value;
    const problems = checkMasterPassword(pw).problems;
    if (pw !== resetForm.elements.namedItem('password_confirmation').value) problems.push('Las contraseñas no coinciden.');
    listProblems(root, problems);
    if (problems.length) return;

    try {
        await busy(resetForm, 'Abriendo tu bóveda…', async () => {
            let vaultKey;
            try {
                vaultKey = await recoverWithRecoveryKey(resetForm.elements.namedItem('recovery_key').value, recoveryVaultKey);
            } catch {
                throw new Error('La clave de recuperación no es correcta.');
            }
            pending = await rewrapForNewPassword(vaultKey, pw, newSaltB64(), cfg.kdf_iterations);
        });
        resetForm.reset();
        helpLink.hidden = true;
        wireRecoveryKeyBlock(newRecovery, pending.recoveryKey, companyName(), finish);
        showStep(root, 'new_recovery');
    } catch (err) {
        status(root, err.message, 'error');
    }
});

async function finish() {
    try {
        const res = await busy(newRecovery, 'Guardando…', () => api(base, { body: pending.payload }));
        pending = null;
        window.location.assign(res.redirect);
    } catch (err) {
        status(root, err.message, 'error');
    }
}

root.querySelector('[data-action="help"]').addEventListener('click', async () => {
    if (!confirm('Se avisará al administrador para que restaure tu acceso tras verificar tu identidad. ¿Continuar?')) return;
    try {
        const res = await api(`${base}/ayuda`);
        root.querySelector('[data-help-message]').textContent = res.message;
        helpLink.hidden = true;
        status(root, '');
        showStep(root, 'help');
    } catch (err) {
        status(root, err.message, 'error');
    }
});
