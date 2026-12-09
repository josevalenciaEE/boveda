import { clearVaultKey } from '../lib/session-keys.js';

// Confirmación antes de acciones sensibles (sin JavaScript en línea, por la CSP)
document.querySelectorAll('form[data-confirm]').forEach((form) => {
    form.addEventListener('submit', (e) => {
        if (!window.confirm(form.dataset.confirm)) e.preventDefault();
    });
});

document.querySelector('[data-logout]')?.addEventListener('submit', () => clearVaultKey());
