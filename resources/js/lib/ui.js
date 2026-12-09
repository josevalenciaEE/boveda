/** Utilidades de interfaz compartidas por las páginas. */

export function readConfig(root) {
    const el = root.querySelector('#config');
    return el ? JSON.parse(el.textContent) : {};
}

export function status(root, message, kind = 'info') {
    const el = root.querySelector('.status');
    if (!el) return;
    el.textContent = message || '';
    el.dataset.kind = kind;
}

export function showStep(root, name) {
    root.querySelectorAll('[data-step]').forEach((el) => {
        el.hidden = el.dataset.step !== name;
    });
    root.querySelectorAll('.steps li').forEach((li) => {
        li.classList.toggle('current', li.dataset.for === name);
    });
    root.querySelector(`[data-step="${name}"] input:not([type=checkbox])`)?.focus();
}

/** Deshabilita el formulario mientras corre una tarea y muestra un mensaje de progreso. */
export async function busy(form, message, fn) {
    const controls = form.querySelectorAll('button, input');
    controls.forEach((c) => (c.disabled = true));
    const btn = form.querySelector('button[type=submit], button.btn');
    const label = btn?.textContent;
    if (btn && message) btn.textContent = message;
    try {
        return await fn();
    } finally {
        controls.forEach((c) => (c.disabled = false));
        if (btn) btn.textContent = label;
    }
}

export function listProblems(root, problems) {
    const ul = root.querySelector('.problems');
    if (!ul) return;
    ul.replaceChildren(...problems.map((p) => Object.assign(document.createElement('li'), { textContent: p })));
    ul.hidden = problems.length === 0;
}

/** Botones Copiar / Descargar y casilla "la guardé" del bloque de clave de recuperación. */
export function wireRecoveryKeyBlock(container, recoveryKey, companyName, onContinue) {
    container.querySelector('[data-recovery-key]').textContent = recoveryKey;
    const saved = container.querySelector('[data-saved]');
    const cont = container.querySelector('[data-action="continue"], [data-action="finish"]');
    saved.checked = false;
    cont.disabled = true;
    saved.onchange = () => (cont.disabled = !saved.checked);
    container.querySelector('[data-action="copy"]').onclick = async (e) => {
        await navigator.clipboard.writeText(recoveryKey);
        e.target.textContent = 'Copiada';
    };
    container.querySelector('[data-action="download"]').onclick = () => {
        const text = `Clave de recuperación — Bóveda ${companyName}\n\n${recoveryKey}\n\nGenerada: ${new Date().toLocaleString('es-CL')}\nGuárdala fuera de este computador. Quien la tenga y acceda a tu correo y a tu Google Authenticator puede recuperar tu bóveda.\n`;
        const a = Object.assign(document.createElement('a'), {
            href: URL.createObjectURL(new Blob([text], { type: 'text/plain' })),
            download: 'clave-recuperacion-boveda.txt',
        });
        a.click();
        URL.revokeObjectURL(a.href);
    };
    cont.onclick = onContinue;
}

export const companyName = () => (document.querySelector('.brand strong') || document.querySelector('.brand span'))?.textContent?.trim() || '';
