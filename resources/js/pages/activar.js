import { checkMasterPassword, createAccount, newSaltB64 } from '../crypto/vault-crypto.js';
import { api } from '../lib/http.js';
import { storeVaultKey } from '../lib/session-keys.js';
import { busy, companyName, listProblems, readConfig, showStep, status, wireRecoveryKeyBlock } from '../lib/ui.js';

const root = document.getElementById('activar');
const cfg = readConfig(root);
const base = `/activar/${encodeURIComponent(cfg.token)}`;
const pwForm = root.querySelector('[data-step="password"]');
const recoveryBlock = root.querySelector('[data-step="recovery"]');
const codeForm = root.querySelector('[data-step="two_factor"]');

let account = null; // { payload, recoveryKey, vaultKey } — solo en memoria hasta confirmar

pwForm.addEventListener('submit', async (e) => {
    e.preventDefault();
    status(root, '');
    const pw = pwForm.elements.namedItem('password').value;
    const problems = checkMasterPassword(pw).problems;
    if (pw !== pwForm.elements.namedItem('password_confirmation').value) problems.push('Las contraseñas no coinciden.');
    if (!pwForm.elements.namedItem('acepta_politica').checked || !pwForm.elements.namedItem('acepta_info_recuperacion').checked) problems.push('Debes aceptar la política y la información de recuperación.');
    listProblems(root, problems);
    if (problems.length) return;

    try {
        await busy(pwForm, 'Generando llaves…', async () => {
            account = await createAccount({
                password: pw,
                salt: newSaltB64(),
                iterations: cfg.kdf_iterations,
                orgPublicKey: cfg.org_public_key,
                createOrganizationKey: cfg.create_organization_key,
            });
        });
        pwForm.elements.namedItem('password').value = '';
        pwForm.elements.namedItem('password_confirmation').value = '';
        wireRecoveryKeyBlock(recoveryBlock, account.recoveryKey, companyName(), sendKeys);
        showStep(root, 'recovery');
    } catch (err) {
        status(root, err.message, 'error');
    }
});

async function sendKeys() {
    try {
        const res = await busy(recoveryBlock, 'Guardando…', () =>
            api(base, { body: { ...account.payload, acepta_politica: true, acepta_info_recuperacion: true } }),
        );
        // la clave de recuperación ya no se necesita en memoria
        account.recoveryKey = null;
        recoveryBlock.querySelector('[data-recovery-key]').textContent = '';
        codeForm.querySelector('[data-qr]').src = res.qr;
        codeForm.querySelector('[data-secret]').textContent = res.secret.match(/.{1,4}/g).join(' ');
        status(root, '');
        showStep(root, 'two_factor');
    } catch (err) {
        status(root, err.message, 'error');
    }
}

codeForm.addEventListener('submit', async (e) => {
    e.preventDefault();
    try {
        await busy(codeForm, 'Verificando…', async () => {
            const res = await api(`${base}/2fa`, { body: { code: codeForm.elements.namedItem('code').value } });
            await storeVaultKey(account.vaultKey);
            account = null;
            window.location.assign(res.redirect);
        });
    } catch (err) {
        codeForm.elements.namedItem('code').value = '';
        status(root, err.message, 'error');
    }
});
